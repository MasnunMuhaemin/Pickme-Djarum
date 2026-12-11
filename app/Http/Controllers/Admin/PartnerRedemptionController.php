<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Partner;
use App\Models\PartnerPayout;
use App\Models\Voucher;
use App\Services\PhotoService;
use App\Services\RewardCreationService;
use App\Services\VoucherRedemptionService;
use App\Support\ActivityLogger;
use App\Support\RewardPresenter;
use App\Support\Waktu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Super admin menukar voucher mitra atas nama mitra, karena mitra tidak membuka portalnya.
 * Aturan tukar sama dengan portal mitra; penukaran dan pembatalan tercatat di log atas nama admin.
 */
class PartnerRedemptionController extends Controller
{
    public function __construct(private PhotoService $photos, private VoucherRedemptionService $redemptions) {}

    public function index(Request $request): Response
    {
        $this->superOnly($request);

        return Inertia::render('admin/tukar-voucher', [
            'partners' => Partner::orderBy('name')->get(['id', 'name', 'type', 'status'])->map(fn (Partner $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'type' => $p->type,
                'status' => $p->status,
            ])->all(),
            'mitra' => (int) $request->query('mitra'),
            'result' => $request->session()->get('admin_redemption'),
        ]);
    }

    /** Cek kode lalu tampilkan kartu konfirmasi; kartu disimpan di session flash. */
    public function lookup(Request $request): RedirectResponse
    {
        $this->superOnly($request);
        $data = $request->validate([
            'mitra' => ['required', 'integer', 'exists:partners,id'],
            'kode' => ['required', 'string', 'max:30'],
        ], ['mitra.required' => 'Pilih mitra atau warung dulu.', 'kode.required' => 'Isi kode voucher dari peserta.']);

        $partner = Partner::findOrFail($data['mitra']);
        $code = RewardCreationService::normalizeCode($data['kode']);
        if ($code === '') {
            return back()->withErrors(['kode' => 'Isi kode voucher dari peserta.']);
        }

        $voucher = Voucher::where('code', $code)->first();
        if (! $voucher) {
            return to_route('admin.mitra.tukar', ['mitra' => $partner->id])->withErrors(['kode' => 'Kode tidak dikenal.']);
        }
        $voucher->load(['voucherType', 'claim.participant', 'partner']);
        if ($voucher->type !== 'voucher' || $voucher->isKuota()) {
            return to_route('admin.mitra.tukar', ['mitra' => $partner->id])
                ->withErrors(['kode' => 'Hanya voucher mitra yang bisa ditukar di sini. Token, bensin, dan kuota diproses di Pemenuhan.']);
        }

        $state = $this->redemptions->state($partner, $code, $voucher)[0];
        $voucher->refresh()->load(['voucherType', 'claim.participant', 'partner']);
        $error = match ($state) {
            'unknown' => 'Kode tidak dikenal.',
            'not_ready' => 'Voucher belum aktif atau belum dikirim ke peserta.',
            'not_mine' => 'Voucher ini milik mitra lain. Pilih mitra sesuai voucher.',
            'expired' => 'Voucher sudah kedaluwarsa.',
            'cancelled' => 'Voucher sudah dibatalkan.',
            default => null,
        };
        if ($error) {
            return to_route('admin.mitra.tukar', ['mitra' => $partner->id])->withErrors(['kode' => $error]);
        }

        return to_route('admin.mitra.tukar', ['mitra' => $partner->id])
            ->with('admin_redemption', $this->card($voucher));
    }

    /** Tandai ditukar; foto bukti opsional dan tidak membatalkan penukaran bila gagal disimpan. */
    public function redeem(Request $request): RedirectResponse
    {
        $this->superOnly($request);
        $data = $request->validate([
            'mitra' => ['required', 'integer', 'exists:partners,id'],
            'kode' => ['required', 'string', 'max:30'],
        ], ['mitra.required' => 'Pilih mitra atau warung dulu.', 'kode.required' => 'Isi kode voucher dari peserta.']);

        $partner = Partner::findOrFail($data['mitra']);
        $code = RewardCreationService::normalizeCode($data['kode']);
        $done = $this->redemptions->redeem($partner, $code, $request->user());
        if (! $done) {
            $voucher = Voucher::where('code', $code)->first();

            return to_route('admin.mitra.tukar', ['mitra' => $partner->id])
                ->withErrors(['kode' => 'Voucher tidak bisa ditukar. Cek kode, mitra, status, dan masa berlakunya.'])
                ->with('admin_redemption', $voucher && in_array($voucher->status, ['sent', 'redeemed'], true)
                    ? $this->card($voucher->load(['voucherType', 'claim.participant', 'partner']))
                    : null);
        }

        $voucher = Voucher::where('code', $code)->firstOrFail();
        $warning = null;
        if ($request->file('photo')) {
            // Foto dicek setelah penukaran: file buruk tidak boleh membatalkan penukaran yang sudah sah.
            $check = validator(['photo' => $request->file('photo')], ['photo' => ['image', 'max:8192']], [
                'photo.image' => 'File bukti harus berupa foto. Penukaran tetap tersimpan.',
                'photo.max' => 'Foto bukti terlalu besar. Penukaran tetap tersimpan.',
            ]);
            if ($check->fails()) {
                $warning = $check->errors()->first('photo');
            } else {
                try {
                    $voucher->update(['proof_path' => $this->photos->storeProof($voucher, $request->file('photo')), 'proof_at' => now()]);
                    ActivityLogger::log('voucher.proof_saved', 'voucher', $voucher->id, [], $request->user());
                } catch (\RuntimeException $e) {
                    $warning = $e->getMessage();
                }
            }
        }

        $redirect = to_route('admin.mitra.tukar', ['mitra' => $partner->id])
            ->with('status', "Voucher {$code} ditandai ditukar.")
            ->with('admin_redemption', $this->card($voucher->fresh(['voucherType', 'claim.participant', 'partner'])));

        return $warning ? $redirect->withErrors(['photo' => $warning]) : $redirect;
    }

    /** Batalkan salah input sebelum rekap minggu itu dibuat. */
    public function cancel(Request $request, Voucher $voucher): RedirectResponse
    {
        $this->superOnly($request);
        $error = $this->redemptions->cancel($voucher, $request->user());
        if ($error) {
            return back()->withErrors(['cancel' => $error]);
        }

        $voucher->refresh()->load(['voucherType', 'claim.participant', 'partner']);

        return to_route('admin.mitra.tukar', ['mitra' => $voucher->partner_id])
            ->with('status', "Penukaran {$voucher->code} dibatalkan.")
            ->with('admin_redemption', $this->card($voucher));
    }

    private function card(Voucher $voucher): array
    {
        $canCancel = $voucher->status === 'redeemed' && ! $voucher->isKuota()
            && ! ($voucher->redeemed_at && PartnerPayout::where('partner_id', $voucher->partner_id)
                ->whereDate('week_start', Waktu::startOfWeek($voucher->redeemed_at)->toDateString())
                ->exists());

        return [
            'id' => $voucher->id,
            'code' => $voucher->code,
            'status' => $voucher->status,
            'partner_id' => $voucher->partner_id,
            'partner' => $voucher->partner?->name ?? '-',
            'name' => $voucher->voucherType?->name ?? 'Voucher',
            'value' => RewardPresenter::rupiah($voucher->amount()),
            'holder' => str($voucher->claim?->participant?->name ?? '-')->trim()->before(' ')->value() ?: '-',
            'redeemed_at' => Waktu::wib($voucher->redeemed_at),
            'proof_url' => $voucher->proof_path ? route('admin.mitra.bukti-tukar', $voucher) : null,
            'can_cancel' => $canCancel,
        ];
    }

    private function superOnly(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Penukaran voucher mitra hanya untuk super admin.');
    }
}
