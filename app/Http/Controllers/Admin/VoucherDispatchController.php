<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Support\ActivityLogger;
use App\Support\AdminQueues;
use App\Support\ExportGuard;
use App\Support\Mask;
use App\Support\Waktu;
use App\Support\WaTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kirim voucher mitra ke peserta lewat WhatsApp. Tombol membuka WhatsApp dengan pesan terisi; status berubah
 * menjadi terkirim setelah admin menandai, atas nama akunnya. (Usulan prototype, belum ada di PRD A1 sampai A8.)
 */
class VoucherDispatchController extends Controller
{
    public function index(Request $request): Response
    {
        // Satu daftar: yang belum dikirim tetap di atas (terlama dulu), yang sudah dikirim tetap tampil di bawahnya
        // supaya admin bisa melihat keduanya. Saringan hanya mempersempit daftar, tidak menghilangkan riwayat.
        $tab = in_array($request->query('tab'), ['perlu', 'sudah'], true) ? $request->query('tab') : 'semua';
        $all = Voucher::query()->where('type', 'voucher')->whereIn('status', ['sent', 'redeemed']);
        $query = (clone $all)
            ->when($tab === 'perlu', fn ($q) => $q->whereNull('sent_at'))
            ->when($tab === 'sudah', fn ($q) => $q->whereNotNull('sent_at'))
            ->orderByRaw('sent_at is not null')
            ->orderByRaw('case when sent_at is null then created_at end asc')
            ->orderByDesc('sent_at');

        $rows = $query->with(['claim.participant', 'partner', 'voucherType'])->limit(300)->get()->map(function (Voucher $v) {
            $participant = $v->claim?->participant;
            $value = 'Rp'.number_format($v->amount(), 0, ',', '.');
            $partner = $v->partner?->name ?? $v->voucherType?->partner_label ?? 'Kopi Grosir';
            $kind = $v->voucherType?->name ?? 'Voucher';
            // Teks pesan diatur admin di Pengaturan > Pesan WhatsApp.
            $message = WaTemplates::render('voucher_dispatch', ['nama' => $participant?->name, 'jenis' => $kind, 'nilai' => $value, 'mitra' => $partner, 'kode' => $v->code]);

            return [
                'id' => $v->id,
                'claim_id' => $v->claim_id,
                'participant_id' => $v->claim?->participant_id,
                'name' => $participant?->name ?? '-',
                'whatsapp' => Mask::forAdmin($participant?->whatsapp),
                'partner' => $partner,
                'kind' => $kind,
                'value' => $value,
                'code' => $v->code,
                'sent_at' => Waktu::wib($v->sent_at, 'd M H:i'),
                'message' => $message,
                'wa' => Mask::waLink($participant?->whatsapp, $message),
            ];
        });

        return Inertia::render('admin/kirim-voucher', [
            'tab' => $tab,
            'counts' => [
                'perlu' => AdminQueues::dispatch()->count(),
                'sudah' => (clone $all)->whereNotNull('sent_at')->count(),
            ],
            'rows' => $rows,
        ]);
    }

    /** Tandai banyak voucher sekaligus dipilih admin di layar Kirim voucher. */
    public function markManySent(Request $request): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'exists:vouchers,id'],
        ]);
        $vouchers = Voucher::whereIn('id', $data['ids'])->where('type', 'voucher')->whereNull('sent_at')->get();
        foreach ($vouchers as $voucher) {
            $voucher->update(['sent_at' => now()]);
        }
        if ($vouchers->isNotEmpty()) {
            ActivityLogger::log('voucher.sent_whatsapp_bulk', 'voucher', null, ['count' => $vouchers->count()], $request->user());
        }

        return back()->with('status', $vouchers->count().' voucher ditandai terkirim.');
    }

    public function markSent(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->type === 'voucher' && ! $voucher->sent_at, 422);
        $voucher->update(['sent_at' => now()]);
        ActivityLogger::log('voucher.sent_whatsapp', 'voucher', $voucher->id, ['code' => $voucher->code], $request->user());

        return back()->with('status', "Voucher {$voucher->code} ditandai terkirim.");
    }

    /** Export semua voucher dan penukarannya. */
    public function export(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'voucher');
        // Default: sama dengan layar Kirim voucher (tab dan pencarian). ?semua_jenis=1: semua voucher dari semua jenis.
        $all = $request->query('semua_jenis') === '1';
        $tab = (string) $request->query('tab');
        $q = trim((string) $request->query('q'));
        $query = Voucher::with(['claim.participant', 'claim.outlet', 'partner', 'voucherType'])
            ->when(! $all, fn ($w) => $w->where('type', 'voucher')->whereIn('status', ['sent', 'redeemed'])
                ->when($tab === 'perlu', fn ($w) => $w->whereNull('sent_at'))
                ->when($tab === 'sudah', fn ($w) => $w->whereNotNull('sent_at'))
                ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('code', 'like', "%{$q}%")
                    ->orWhereHas('claim.participant', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('whatsapp', 'like', "%{$q}%"))
                    ->orWhereHas('partner', fn ($p) => $p->where('name', 'like', "%{$q}%"))
                    ->orWhereHas('voucherType', fn ($t) => $t->where('name', 'like', "%{$q}%")))))
            ->orderBy('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Voucher ID', 'Kode voucher', 'Klaim ID', 'Kode klaim', 'Peserta ID', 'Peserta', 'Warung ID',
                'Mitra ID', 'Mitra', 'Jenis', 'Nilai', 'Status', 'Dikirim', 'Ditukar', 'Foto bukti']);
            $query->chunk(500, function ($vouchers) use ($out) {
                foreach ($vouchers as $v) {
                    fputcsv($out, [
                        $v->id, $v->code, $v->claim_id, $v->claim?->claim_code, $v->claim?->participant_id,
                        $v->claim?->participant?->name, $v->claim?->outlet_id, $v->partner_id,
                        $v->partner?->name ?? $v->voucherType?->partner_label, $v->voucherType?->name ?? $v->type,
                        $v->amount(), $v->status, Waktu::wib($v->sent_at, 'Y-m-d H:i'),
                        Waktu::wib($v->redeemed_at, 'Y-m-d H:i'), $v->proof_path ? 'Ada' : 'Tidak ada',
                    ]);
                }
            });
            fclose($out);
        }, $all ? 'voucher-semua-jenis.csv' : 'kirim-voucher.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
