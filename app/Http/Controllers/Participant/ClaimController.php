<?php

namespace App\Http\Controllers\Participant;

use App\Http\Controllers\Controller;
use App\Http\Requests\PhotoUploadRequest;
use App\Http\Requests\SlotCodeRequest;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Voucher;
use App\Services\ClaimFlagService;
use App\Services\ClaimVerificationService;
use App\Services\DeviceService;
use App\Services\PackCodeService;
use App\Services\PhotoService;
use App\Services\RewardCreationService;
use App\Services\SlotAssignmentService;
use App\Support\RewardPresenter;
use App\Support\Waktu;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ClaimController extends Controller
{
    private function participant(Request $request): Participant
    {
        return Participant::findOrFail($request->session()->get('participant_id'));
    }

    private function outletCode(Request $request): string
    {
        // Warung hasil scan QR papan (sesi) diutamakan: isian dari HP tidak bisa memindahkan klaim ke warung lain,
        // sehingga QR bungkus yang terikat warung tidak bisa dipakai tanpa memindai papan warung itu.
        return strtoupper((string) ($request->session()->get('claim_outlet') ?: $request->input('outlet') ?: 'W07'));
    }

    /** Batas klaim harian per peserta; klaim yang ditolak tidak dihitung. */
    private function dailyLimitReached(Request $request): bool
    {
        $id = $request->session()->get('participant_id');

        $limit = Participant::dailyClaimLimit();

        return $id && $limit > 0 && Participant::claimsTodayOf($id) >= $limit;
    }

    /** P5: foto bungkus. Jam server saat kamera dibuka dipakai untuk watermark (PRD FR-35). */
    public function showPhoto(Request $request): Response|RedirectResponse
    {
        // Dicek sebelum kamera dibuka supaya peserta tidak memfoto sia-sia.
        if ($this->dailyLimitReached($request)) {
            return to_route('participant.home')->withErrors(['limit' => 'Batas klaim hari ini tercapai.']);
        }
        $outlet = Outlet::with('board')->where('code', $this->outletCode($request))->first();
        // Foto sudah terkirim tapi klaim belum dapat kotak (mis. benefit yang dibuka habis): lanjutkan klaim itu.
        if ($outlet && $this->participant($request)->claims()->where('status', 'draft')->whereNull('slot_id')->where('outlet_id', $outlet->id)->whereHas('photo')->exists()) {
            return to_route('participant.slot');
        }
        if ($outlet && ! $outlet->board->slots()->where('status', 'empty')->exists()) {
            return to_route('participant.home')->withErrors(['full' => 'Kartu di warung ini sudah habis. Coba klaim di warung lain.']);
        }

        $openedAt = now();
        $request->session()->put('photo_opened_at', $openedAt->toIso8601String());

        return Inertia::render('participant/foto', [
            'outlet' => $this->outletCode($request),
            'openedAt' => Waktu::wib($openedAt, 'H:i:s'),
            // Admin bisa mematikan wajib QR produk per warung (QR produk > Per warung): cukup foto produk.
            'packRequired' => ! $outlet || PackCodeService::requiredAt($outlet),
            'claim' => null,
        ]);
    }

    /**
     * Cek QR bungkus rokok (tanpa foto) untuk notifikasi cepat di layar foto. Pengecekan final tetap di storePhoto.
     * Setiap percobaan dicatat, termasuk "tidak terbaca" dari HP.
     */
    public function checkPack(Request $request, PackCodeService $packs): JsonResponse
    {
        $data = $request->validate(['code' => ['nullable', 'string', 'max:500']]);
        $outlet = Outlet::where('code', $this->outletCode($request))->firstOrFail();
        $participant = $this->participant($request);
        [$state, $pack] = $packs->check($data['code'] ?? null, $outlet, $participant, reserve: true);
        $packs->record($state, $participant, $outlet, $data['code'] ?? null, null, $request->input('device_id'));

        return response()->json([
            'state' => $state,
            'message' => $state === 'wrong_outlet'
                ? PackCodeService::MESSAGES['wrong_outlet'].' Produk ini dari warung '.$pack?->outlet?->code.'.'
                : PackCodeService::MESSAGES[$state],
            'code' => $pack?->code,
        ]);
    }

    public function storePhoto(
        Request $request,
        PhotoUploadRequest $form,
        PhotoService $photos,
        SlotAssignmentService $slots,
        ClaimFlagService $flagger,
        DeviceService $devices,
        PackCodeService $packs,
    ): RedirectResponse {
        $participant = $this->participant($request);
        // Dicek lagi di sini supaya batas tidak bisa dilewati dengan mengirim foto langsung.
        if ($this->dailyLimitReached($request)) {
            return to_route('participant.home')->withErrors(['limit' => 'Batas klaim hari ini tercapai.']);
        }
        $outlet = Outlet::where('code', $this->outletCode($request))->firstOrFail();
        $openedAt = $request->session()->pull('photo_opened_at');
        $openedAt = $openedAt ? Carbon::parse($openedAt) : null;

        // QR bungkus rokok wajib (kecuali dimatikan admin untuk warung ini): dipakai di transaksi yang sama
        // dengan pembuatan klaim (baris kode dikunci).
        $packRequired = PackCodeService::requiredAt($outlet);
        $packCode = $packRequired ? $request->input('pack_code') : null;
        $triedByOthers = $packs->triedByOthers($packCode, $participant);

        // Kunci baris peserta: dua kiriman bersamaan tidak bisa sama-sama lolos batas harian.
        [$claim, $packState] = DB::transaction(function () use ($request, $slots, $participant, $outlet, $packs, $packCode, $packRequired) {
            Participant::whereKey($participant->id)->lockForUpdate()->first();
            if ($this->dailyLimitReached($request)) {
                return [null, 'limit'];
            }
            if (! $packRequired) {
                return [$slots->createClaim($participant, $outlet), 'ok'];
            }
            [$state] = $packs->check($packCode, $outlet, $participant);
            if ($state !== 'ok') {
                return [null, $state];
            }
            $claim = $slots->createClaim($participant, $outlet);
            $state = $packs->consume($packCode, $outlet, $participant, $claim);
            if ($state !== 'ok') {
                // Kalah cepat dari kiriman lain dengan QR yang sama: batalkan klaim ini.
                $claim->delete();

                return [null, $state];
            }

            return [$claim, 'ok'];
        });
        if ($packState === 'limit') {
            return to_route('participant.home')->withErrors(['limit' => 'Batas klaim hari ini tercapai.']);
        }
        if ($packRequired) {
            $packs->record($packState, $participant, $outlet, $packCode, $claim, $request->input('device_id'));
        }
        if (! $claim) {
            return back()->withErrors(['pack_code' => PackCodeService::MESSAGES[$packState]]);
        }

        try {
            $result = $photos->store($claim, $request->file('photo'), $openedAt);
        } catch (\RuntimeException) {
            // Bungkus peserta tidak boleh hangus karena foto gagal disimpan.
            $packs->release($claim);
            $claim->delete();

            return back()->withErrors(['photo' => 'Foto belum terbaca, coba ambil ulang.']);
        }

        // Catat perangkat yang dipakai saat klaim; klaim dari HP yang juga dipakai akun lain ditandai untuk diperiksa admin.
        $devices->track($request, $participant, 'claim');
        $flags = $flagger->photoFlags($claim, $result, $openedAt);
        if ($devices->sharesDevice($participant)) {
            $flags[] = 'shared_device';
        }
        if ($triedByOthers) {
            $flags[] = 'pack_tried_by_others';
        }
        $claim->update(['flag' => Claim::joinFlags($flags)]);

        $assigned = $slots->assignToClaim($claim);
        if (isset($assigned['error'])) {
            return to_route('participant.home')->withErrors(['claim' => $assigned['error']]);
        }

        // P6: papan slot dengan slot yang ditunjuk; peserta memasukkan kode slot, lalu hadiah dibuka di Klaim berhasil.
        return to_route('participant.slot');
    }

    /** P6: slot yang ditunjuk dan input kode. */
    public function showSlot(Request $request): Response|RedirectResponse
    {
        $claim = $this->activeDraft($request);
        if ($claim && ! $claim->slot_id) {
            $assigned = app(SlotAssignmentService::class)->assignToClaim($claim);
            if (isset($assigned['error'])) {
                return to_route('participant.home')->withErrors(['claim' => $assigned['error']]);
            }
            $claim = $claim->fresh('slot');
        }

        $outlet = Outlet::with('board.slots')->where('code', $this->outletCode($request))->firstOrFail();

        return Inertia::render('participant/slot', [
            'claim' => $claim ? [
                'id' => $claim->id,
                'status' => $claim->status,
                'claim_code' => $claim->claim_code,
                'slot' => $claim->slot ? [
                    'position' => $claim->slot->position,
                    // Kode tidak dikirim ke HP: peserta membacanya dari kotak gosok di hadiah fisik.
                    'code' => null,
                ] : null,
            ] : null,
            'board' => $outlet->board->slots->map(fn ($s) => [
                'position' => $s->position,
                'status' => $s->status,
            ]),
        ]);
    }

    public function submitCode(
        Request $request,
        SlotCodeRequest $form,
        ClaimVerificationService $verification,
        RewardCreationService $rewards
    ): RedirectResponse {
        $claim = $this->activeDraft($request);
        if (! $claim || ! $claim->slot_id) {
            return to_route('participant.home')->withErrors(['claim' => 'Klaim tidak ditemukan atau benefit belum ditunjuk.']);
        }

        $result = $verification->submitCode($claim, $form->input('code'));
        if (isset($result['error'])) {
            return back()->withErrors(['code' => $result['error']]);
        }

        $rewards->create($result['claim']);

        return to_route('participant.klaim.berhasil');
    }

    /** Klaim yang ditolak admin: alasan, kartu cap (nomornya tetap terpakai), dan bantuan admin. */
    public function showRejected(Request $request, string $code): Response
    {
        $participant = $this->participant($request);
        $claim = $participant->claims()->where('claim_code', $code)->where('status', 'rejected')->firstOrFail();

        return Inertia::render('participant/klaim-ditolak', [
            'claim' => [
                'claim_code' => $claim->claim_code,
                'reason' => $claim->reject_reason,
                'rejected_at' => Waktu::wib($claim->rejected_at, 'd M Y H:i'),
            ],
            'capTrail' => $participant->capTrail(),
            'hasMystery' => RewardController::mysteryReward($participant) !== null,
            'dailyLimit' => Participant::dailyClaimLimit(),
            'adminWhatsapp' => config('participant.admin_whatsapp'),
        ]);
    }

    /** P7: hasil klaim, diisi dari data hadiah klaim terakhir yang disetujui. */
    public function showSuccess(Request $request): Response|RedirectResponse
    {
        $participant = $this->participant($request);
        $claim = $participant->claims()->where('status', 'approved')->with(['voucher', 'gifts', 'outlet'])->latest('submitted_at')->first();
        if (! $claim) {
            return to_route('participant.hadiah');
        }

        // Hadiah klaim ini sendiri; mystery gift bisa menempel ke klaim yang sama dan dipisah di bawah.
        $ownGift = $claim->gifts->firstWhere('type', '!=', 'mystery_pack');
        $reward = $claim->voucher
            ? RewardPresenter::voucher($claim->voucher)
            : ($ownGift ? RewardPresenter::gift($ownGift) : null);

        return Inertia::render('participant/klaim-berhasil', [
            'reward' => $reward,
            'mystery' => $this->mysteryEarnedBy($claim),
            'claim' => [
                'claim_code' => $claim->claim_code,
                'outlet' => $claim->outlet->code,
                'slot' => $claim->slot?->position,
                'submitted_at' => Waktu::wib($claim->submitted_at, 'd M Y H:i'),
            ],
            'caps' => $participant->fresh()->caps,
            'capTrail' => $participant->capTrail(),
            'hasMystery' => RewardController::mysteryReward($participant) !== null,
        ]);
    }

    /**
     * Mystery gift yang terbentuk karena klaim ini (cap ke-5), untuk pemberitahuan di layar hasil klaim.
     * Mystery gift dibuat dalam transaksi yang sama segera setelah klaim disetujui.
     */
    private function mysteryEarnedBy(Claim $claim): ?array
    {
        if (! $claim->submitted_at) {
            return null;
        }

        $claimIds = Claim::where('participant_id', $claim->participant_id)->pluck('id');
        $since = $claim->submitted_at->copy()->subSeconds(5);

        $voucher = Voucher::whereIn('claim_id', $claimIds)->where('source', 'mystery')->where('created_at', '>=', $since)->first();
        if ($voucher) {
            return RewardPresenter::voucher($voucher);
        }

        $gift = Gift::whereIn('claim_id', $claimIds)->where('type', 'mystery_pack')->where('created_at', '>=', $since)->first();

        return $gift ? RewardPresenter::gift($gift) : null;
    }

    private function activeDraft(Request $request): ?Claim
    {
        return $this->participant($request)
            ->claims()
            ->where('status', 'draft')
            ->with('slot')
            ->latest()
            ->first();
    }
}
