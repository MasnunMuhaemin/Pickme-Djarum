<?php

namespace App\Services;

use App\Models\Participant;
use App\Models\Partner;
use App\Models\PartnerPayout;
use App\Models\Slot;
use App\Models\User;
use App\Models\Voucher;
use App\Support\ActivityLogger;
use App\Support\Waktu;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Aturan tukar voucher mitra, dipakai portal mitra dan halaman admin (super admin menukar atas nama mitra).
 * Tukar hanya untuk voucher mitra berstatus terkirim, belum kedaluwarsa, dan milik mitra itu.
 */
class VoucherRedemptionService
{
    /** @return array{0: string, 1: ?Voucher} */
    public function state(Partner $partner, string $code, ?Voucher $voucher = null): array
    {
        $voucher ??= Voucher::where('code', $code)->first();
        if (! $voucher) {
            // Kode sudah disiapkan di slot tapi belum diklaim peserta.
            return [Slot::where('voucher_code', $code)->exists() ? 'not_ready' : 'unknown', null];
        }
        // Token, bensin, dan pulsa/kuota tidak ditukar dengan kode di mitra.
        if ($voucher->type !== 'voucher' || $voucher->isKuota()) {
            return ['unknown', null];
        }
        // Voucher warung yang terbit sebelum akun warung ini dibuat: ambil alih lalu lanjutkan.
        if ($voucher->partner_id === null && $partner->adoptOutletVouchers() > 0) {
            $voucher->refresh();
        }
        if ($voucher->partner_id !== $partner->id) {
            return ['not_mine', null];
        }

        return match ($voucher->status) {
            'redeemed' => ['redeemed', $voucher],
            'cancelled' => ['cancelled', $voucher],
            'sent' => $voucher->isExpired() ? ['expired', null] : ['valid', $voucher],
            default => ['not_ready', null],
        };
    }

    /** Tukar sekali dan final. Aktor dicatat: mitra sendiri atau admin yang menukar atas namanya. */
    public function redeem(Partner $partner, string $code, Participant|Partner|User $actor): bool
    {
        return DB::transaction(function () use ($partner, $code, $actor) {
            $voucher = Voucher::where('code', $code)->lockForUpdate()->first();
            if ($this->state($partner, $code, $voucher)[0] !== 'valid') {
                return false;
            }
            $voucher->update(['status' => 'redeemed', 'redeemed_at' => now(), 'sent_at' => $voucher->sent_at ?? now()]);
            ActivityLogger::log('voucher.redeemed', 'voucher', $voucher->id, [], $actor);

            return true;
        });
    }

    /**
     * Batalkan penukaran karena salah input admin. Ditolak bila rekap minggu itu sudah dibuat: angka rekap yang
     * tersimpan tidak boleh berubah diam-diam, koreksi harus lewat menu rekap.
     */
    public function cancel(Voucher $voucher, User $actor): ?string
    {
        return DB::transaction(function () use ($voucher, $actor) {
            $voucher = Voucher::whereKey($voucher->id)->lockForUpdate()->firstOrFail();
            if ($voucher->status !== 'redeemed' || $voucher->isKuota()) {
                return 'Voucher ini tidak bisa dibatalkan.';
            }
            $week = $voucher->redeemed_at ? Waktu::startOfWeek($voucher->redeemed_at)->toDateString() : null;
            if ($week && PartnerPayout::where('partner_id', $voucher->partner_id)->whereDate('week_start', $week)->exists()) {
                return 'Rekap minggu penukaran ini sudah dibuat. Pakai koreksi rekap, bukan batalkan penukaran.';
            }

            $proof = $voucher->proof_path;
            $redeemedAt = $voucher->redeemed_at;
            $voucher->update(['status' => 'sent', 'redeemed_at' => null, 'proof_path' => null, 'proof_at' => null]);
            if ($proof) {
                Storage::disk('local')->delete($proof);
            }
            ActivityLogger::log('voucher.redeem_cancelled', 'voucher', $voucher->id, ['redeemed_at' => $redeemedAt?->toDateTimeString()], $actor);

            return null;
        });
    }
}
