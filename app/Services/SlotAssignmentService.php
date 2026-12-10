<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Support\ActivityLogger;
use App\Support\OpenPrizes;
use Illuminate\Support\Facades\DB;

class SlotAssignmentService
{
    public function createClaim(Participant $participant, Outlet $outlet): Claim
    {
        return $participant->claims()->create([
            'outlet_id' => $outlet->id,
            'claim_code' => $this->claimCode(),
            'status' => 'draft',
        ]);
    }

    public function assignToClaim(Claim $claim): array
    {
        if ($claim->slot_id) {
            $claim->load('slot');
            // Saran lama untuk hadiah yang sekarang ditutup admin dilepas, lalu dipilihkan ulang.
            if ($claim->status !== 'draft' || ! $claim->slot || $claim->slot->status === 'used' || OpenPrizes::allows($claim->slot)) {
                return ['claim' => $claim];
            }
            $claim->update(['slot_id' => null, 'code' => null]);
        }

        $outlet = $claim->outlet;
        if (! $outlet->isActive()) {
            return ['error' => 'Warung ini sedang dijeda. Coba lagi nanti.'];
        }

        return DB::transaction(function () use ($claim, $outlet) {
            // Saran slot tanpa penahanan: utamakan slot kosong yang belum disarankan ke peserta lain.
            $suggested = Claim::where('status', 'draft')->whereNotNull('slot_id')->pluck('slot_id');
            $pick = fn ($query) => (clone $query)->whereNotIn('id', $suggested)->inRandomOrder()->first()
                ?? $query->inRandomOrder()->first();
            // Hadiah yang sedang dibuka admin (Pengaturan > Hadiah yang bisa didapat) didahulukan.
            $slot = $pick(OpenPrizes::scope($outlet->board->slots()->where('status', '!=', 'used'))->lockForUpdate());
            if (! $slot) {
                // Yang dibuka sudah habis di warung ini: pakai sisa kotak lain supaya peserta tidak gagal klaim.
                $slot = $pick($outlet->board->slots()->where('status', '!=', 'used')->lockForUpdate());
            }

            if (! $slot) {
                return ['error' => 'Semua kartu di warung ini sudah diambil.'];
            }

            // slot_id unik per klaim: saran lama di klaim draf lain dilepas.
            Claim::where('slot_id', $slot->id)->where('status', 'draft')->where('id', '!=', $claim->id)->update(['slot_id' => null, 'code' => null]);
            $claim->update(['slot_id' => $slot->id, 'code' => $slot->code]);
            ActivityLogger::log('slot.assigned', 'claim', $claim->id, ['slot' => $slot->position], $claim->participant);

            return ['claim' => $claim->fresh()->load('slot')];
        });
    }

    /** Kode klaim KLM + 4 angka, tanpa spasi dan tanpa strip (seragam dengan kode slot dan kode voucher). */
    private function claimCode(): string
    {
        do {
            $code = 'KLM'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT);
        } while (Claim::where('claim_code', $code)->exists());

        return $code;
    }
}
