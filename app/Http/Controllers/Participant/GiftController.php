<?php

namespace App\Http\Controllers\Participant;

use App\Http\Controllers\Controller;
use App\Http\Requests\DestinationRequest;
use App\Models\Gift;
use App\Models\Participant;
use App\Models\Voucher;
use App\Support\ActivityLogger;
use App\Support\RewardPresenter;
use App\Support\Waktu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GiftController extends Controller
{
    /** Detail hadiah barang (merchandise, limited edition, bungkus gratis mystery gift) milik peserta. */
    public function show(Request $request, int $giftId): Response
    {
        $gift = $this->gift($this->participant($request), $giftId)->load('claim.outlet');
        // Alamat tersimpan sebagai "alamat Catatan: catatan" (data lama, sebelum barang diambil di warung).
        [$address, $note] = array_pad(explode(' Catatan: ', (string) $gift->address, 2), 2, null);

        return Inertia::render('participant/hadiah-barang', [
            'gift' => [
                'id' => $gift->id,
                'area' => $gift->area,
                'address' => $address ?: null,
                'note' => $note ?: null,
                'claim_code' => $gift->claim?->claim_code,
                'outlet' => $gift->claim?->outlet ? "{$gift->claim->outlet->code} · {$gift->claim->outlet->name}" : null,
                'received_at' => Waktu::wib($gift->created_at, 'd M Y'),
            ],
            'reward' => RewardPresenter::gift($gift),
        ]);
    }

    /**
     * Nomor tujuan token listrik (nomor meter) atau pulsa/kuota (nomor HP): bisa diisi saat menunggu data atau setelah nomor ditolak. Setelah ditolak
     * sebanyak batas di pengaturan, status menjadi perlu bantuan admin (PRD FR-16).
     */
    public function showDestination(Request $request, ?int $voucherId = null): Response|RedirectResponse
    {
        $participant = $this->participant($request);
        $voucher = $this->voucher($participant, $voucherId);
        if (! $this->canFillDestination($voucher)) {
            return to_route('participant.hadiah');
        }

        return Inertia::render('participant/nomor-tujuan', [
            'voucher' => [...$voucher->only(['id', 'type', 'status', 'failed_attempts']), 'kuota' => $voucher->isKuota()],
            'reward' => RewardPresenter::voucher($voucher),
            'maxFailures' => config('participant.destination_max_failures'),
        ]);
    }

    public function storeDestination(DestinationRequest $request, ?int $voucherId = null): RedirectResponse
    {
        $participant = $this->participant($request);
        $voucher = $this->voucher($participant, $voucherId);
        if (! $this->canFillDestination($voucher)) {
            return to_route('participant.hadiah');
        }

        if ($voucher->isKuota()) {
            $request->validate(['destination' => ['regex:/^08[0-9]{8,11}$/']], ['destination.regex' => 'Nomor HP diawali 08, 10 sampai 13 angka.']);
        }

        $voucher->update([
            'destination' => $request->validated('destination'),
            'status' => 'pending_process',
        ]);
        ActivityLogger::log('voucher.destination_saved', 'voucher', $voucher->id, [], $participant);

        return to_route('participant.terima-kasih');
    }

    private function canFillDestination(Voucher $voucher): bool
    {
        return ($voucher->type === 'token' || $voucher->isKuota())
            && in_array($voucher->status, ['pending_data', 'rejected'], true)
            && $voucher->failed_attempts < config('participant.destination_max_failures');
    }

    private function participant(Request $request): Participant
    {
        return Participant::findOrFail($request->session()->get('participant_id'));
    }

    private function gift(Participant $participant, ?int $id): Gift
    {
        $query = Gift::whereHas('claim', fn ($q) => $q->where('participant_id', $participant->id));

        return $id ? $query->where('id', $id)->firstOrFail() : $query->latest()->firstOrFail();
    }

    private function voucher(Participant $participant, ?int $id): Voucher
    {
        $query = Voucher::whereHas('claim', fn ($q) => $q->where('participant_id', $participant->id));

        return $id ? $query->where('id', $id)->firstOrFail() : $query->latest()->firstOrFail();
    }
}
