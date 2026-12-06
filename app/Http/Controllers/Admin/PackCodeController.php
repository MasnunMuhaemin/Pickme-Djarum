<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\PackCode;
use App\Models\PackScan;
use App\Services\PackCodeService;
use App\Support\ActivityLogger;
use App\Support\ExportGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * QR bungkus rokok: buat kode per warung, cetak, pantau pemakaian, dan percobaan gagal (tidak terbaca, tidak dikenal,
 * warung lain, sudah dipakai). Setiap kode hanya berlaku di warungnya dan sekali pakai.
 */
class PackCodeController extends Controller
{
    public const RESULTS = [
        'ok' => 'Berhasil',
        'unreadable' => 'Tidak terbaca',
        'outlet_qr' => 'Memindai QR warung',
        'unknown' => 'Tidak dikenal',
        'wrong_outlet' => 'Warung lain',
        'used' => 'Sudah dipakai',
    ];

    public function index(Request $request): Response
    {
        $codes = $this->filtered($request)->with(['outlet', 'participant', 'claim'])->paginate(50)->withQueryString();
        $perOutlet = PackCode::selectRaw("outlet_id, count(*) as total, sum(case when status = 'used' then 1 else 0 end) as used, sum(case when status = 'reserved' then 1 else 0 end) as reserved")
            ->groupBy('outlet_id')->get()->keyBy('outlet_id');
        $outlets = Outlet::whereNull('archived_at')->orderBy('code')->get(['id', 'code', 'name']);
        $optional = PackCodeService::optionalOutlets();
        // QR yang dicoba lebih dari satu akun: tanda bungkus difoto/dibagikan ke orang lain.
        $shared = PackScan::whereNotNull('code')->whereNotNull('participant_id')
            ->selectRaw('code, count(distinct participant_id) as people')->groupBy('code')->havingRaw('count(distinct participant_id) > 1')->get();

        return Inertia::render('admin/qr-bungkus', [
            'summary' => [
                'total' => PackCode::count(),
                'used' => PackCode::where('status', 'used')->count(),
                'reserved' => PackCode::where('status', 'reserved')->count(),
                'failed' => PackScan::where('result', '!=', 'ok')->count(),
                'shared' => $shared->count(),
            ],
            'outlets' => $outlets->map(fn (Outlet $o) => [
                'id' => $o->id,
                'code' => $o->code,
                'name' => $o->name,
                'total' => (int) ($perOutlet[$o->id]->total ?? 0),
                'used' => (int) ($perOutlet[$o->id]->used ?? 0),
                'reserved' => (int) ($perOutlet[$o->id]->reserved ?? 0),
                'qr_required' => ! in_array($o->id, $optional, true),
            ]),
            'codes' => $codes->through(fn (PackCode $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'outlet' => $p->outlet?->code,
                'batch' => $p->batch,
                'status' => $p->status,
                'participant_id' => $p->participant_id,
                'participant' => $p->participant?->name,
                'claim_id' => $p->claim_id,
                'claim' => $p->claim?->claim_code,
                'used_at' => $p->used_at?->format('d/m/Y H:i'),
            ]),
            'pagination' => ['current' => $codes->currentPage(), 'last' => $codes->lastPage(), 'total' => $codes->total()],
            'attempts' => PackScan::with(['participant', 'outlet'])->where('result', '!=', 'ok')->latest('id')->limit(100)->get()
                ->map(fn (PackScan $s) => [
                    'id' => $s->id,
                    'at' => $s->created_at?->format('d/m/Y H:i'),
                    'result' => self::RESULTS[$s->result] ?? $s->result,
                    'code' => $s->code,
                    'outlet' => $s->outlet?->code,
                    'participant_id' => $s->participant_id,
                    'participant' => $s->participant?->name,
                ]),
            'sharedCodes' => $shared->pluck('people', 'code'),
            'filters' => [
                'q' => (string) $request->query('q'), 'warung' => (string) $request->query('warung'),
                'status' => (string) $request->query('status'), 'sort' => (string) $request->query('sort'), 'dir' => (string) $request->query('dir'),
            ],
        ]);
    }

    /** Buat kode baru untuk satu warung (mis. bungkus tambahan). */
    public function store(Request $request, PackCodeService $packs): RedirectResponse
    {
        $data = $request->validate(
            ['outlet_id' => ['required', 'exists:outlets,id'], 'count' => ['required', 'integer', 'min:1', 'max:2000']],
            ['outlet_id.required' => 'Pilih warung.', 'count.max' => 'Maksimal 2.000 kode sekali buat.'],
        );
        $outlet = Outlet::findOrFail($data['outlet_id']);
        $batch = $packs->generate($outlet, (int) $data['count']);
        ActivityLogger::log('pack.generated', 'outlet', $outlet->id, ['count' => (int) $data['count'], 'batch' => $batch], $request->user());

        return back()->with('status', "{$data['count']} QR produk dibuat untuk {$outlet->code} (batch {$batch}).");
    }

    /** Detail satu kode: gambar QR, status, siapa yang memakai, dan riwayat setiap pemindaian. */
    public function show(PackCode $packCode): Response
    {
        $packCode->load(['outlet', 'participant', 'claim']);

        return Inertia::render('admin/qr-bungkus-detail', [
            'pack' => [
                'id' => $packCode->id,
                'code' => $packCode->code,
                'outlet_id' => $packCode->outlet_id,
                'outlet' => $packCode->outlet ? "{$packCode->outlet->code} · {$packCode->outlet->name}" : '-',
                'batch' => $packCode->batch,
                'status' => $packCode->status,
                'participant_id' => $packCode->participant_id,
                'participant' => $packCode->participant?->name,
                'claim_id' => $packCode->claim_id,
                'claim' => $packCode->claim?->claim_code,
                'used_at' => $packCode->used_at?->format('d/m/Y H:i'),
                'created' => $packCode->created_at?->format('d/m/Y H:i'),
                // Hanya QR yang belum pernah dipindai yang boleh dipindah atau dihapus (yang lain menjadi bukti riwayat).
                'editable' => $packCode->status === 'unused',
            ],
            'scans' => PackScan::with(['participant', 'outlet'])->where('code', $packCode->code)->latest('id')->get()->map(fn (PackScan $s) => [
                'id' => $s->id,
                'at' => $s->created_at?->format('d/m/Y H:i:s'),
                'result' => self::RESULTS[$s->result] ?? $s->result,
                'ok' => $s->result === 'ok',
                'outlet' => $s->outlet?->code,
                'participant_id' => $s->participant_id,
                'participant' => $s->participant?->name,
                'claim_id' => $s->claim_id,
            ]),
            'outlets' => Outlet::whereNull('archived_at')->orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /** Pindahkan satu kode ke warung lain (salah input). Hanya yang belum dipindai. */
    public function update(Request $request, PackCode $packCode): RedirectResponse
    {
        $data = $request->validate(['outlet_id' => ['required', 'exists:outlets,id']], ['outlet_id.required' => 'Pilih warung.']);
        if ($packCode->status !== 'unused') {
            return back()->withErrors(['pack' => 'QR yang sudah dipindai atau dipakai tidak bisa dipindah.']);
        }
        $from = $packCode->outlet?->code;
        $packCode->update(['outlet_id' => $data['outlet_id']]);
        $to = $packCode->fresh('outlet')->outlet?->code;
        ActivityLogger::log('pack.moved', 'outlet', (int) $data['outlet_id'], ['code' => $packCode->code, 'from' => $from, 'to' => $to], $request->user());

        return back()->with('status', "QR {$packCode->code} dipindah dari {$from} ke {$to}.");
    }

    /** Hapus satu kode (salah input). Hanya yang belum dipindai. */
    public function destroy(Request $request, PackCode $packCode): RedirectResponse
    {
        if ($packCode->status !== 'unused') {
            return back()->withErrors(['pack' => 'QR yang sudah dipindai atau dipakai tidak bisa dihapus.']);
        }
        $packCode->delete();
        ActivityLogger::log('pack.deleted', 'outlet', $packCode->outlet_id, ['code' => $packCode->code, 'count' => 1], $request->user());

        return to_route('admin.qr-bungkus')->with('status', "QR {$packCode->code} dihapus.");
    }

    /** Wajib scan QR produk saat klaim di warung ini, atau cukup foto produk (lihat PackCodeService::optionalOutlets). */
    public function toggleRequired(Request $request, Outlet $outlet): RedirectResponse
    {
        $required = ! PackCodeService::requiredAt($outlet);
        PackCodeService::setRequired($outlet->id, $required);
        ActivityLogger::log('pack.required_toggled', 'outlet', $outlet->id, ['required' => $required], $request->user());

        return back()->with('status', $required
            ? "Klaim di {$outlet->code} kembali wajib scan QR produk."
            : "Klaim di {$outlet->code} tidak wajib scan QR produk: peserta cukup foto produk.");
    }

    /** Ubah jumlah QR satu warung (salah input jumlah). */
    public function setOutletTotal(Request $request, Outlet $outlet, PackCodeService $packs): RedirectResponse
    {
        $data = $request->validate(['total' => ['required', 'integer', 'min:0', 'max:5000']], [
            'total.required' => 'Isi jumlah QR yang benar.', 'total.max' => 'Maksimal 5.000 QR per warung.',
        ]);
        $before = PackCode::where('outlet_id', $outlet->id)->count();
        try {
            $result = $packs->setOutletTotal($outlet, (int) $data['total']);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['total' => $e->getMessage()]);
        }
        ActivityLogger::log('pack.total_changed', 'outlet', $outlet->id, ['from' => $before, 'to' => (int) $data['total']] + $result, $request->user());

        return back()->with('status', "QR {$outlet->code}: {$before} menjadi {$data['total']}"
            .($result['added'] ? " ({$result['added']} QR baru dibuat)." : ($result['removed'] ? " ({$result['removed']} QR belum dipindai dihapus)." : '.')));
    }

    /** Pindahkan semua QR warung yang belum dipindai ke warung lain (salah warung). */
    public function moveOutlet(Request $request, Outlet $outlet): RedirectResponse
    {
        $data = $request->validate(['outlet_id' => ['required', 'exists:outlets,id']], ['outlet_id.required' => 'Pilih warung tujuan.']);
        $to = Outlet::findOrFail($data['outlet_id']);
        if ($to->id === $outlet->id) {
            return back()->withErrors(['outlet_id' => 'Pilih warung lain.']);
        }
        $count = PackCode::where('outlet_id', $outlet->id)->where('status', 'unused')->update(['outlet_id' => $to->id]);
        ActivityLogger::log('pack.moved', 'outlet', $to->id, ['from' => $outlet->code, 'to' => $to->code, 'count' => $count], $request->user());

        return back()->with('status', "{$count} QR dipindah dari {$outlet->code} ke {$to->code}. QR yang sudah dipindai tetap di {$outlet->code}.");
    }

    /** Hapus semua QR warung yang belum dipindai. */
    public function destroyOutlet(Request $request, Outlet $outlet): RedirectResponse
    {
        $count = PackCode::where('outlet_id', $outlet->id)->where('status', 'unused')->delete();
        ActivityLogger::log('pack.deleted', 'outlet', $outlet->id, ['count' => $count, 'outlet' => $outlet->code], $request->user());

        return back()->with('status', "{$count} QR {$outlet->code} yang belum dipindai dihapus.");
    }

    /** Export kode sesuai filter dan urutan yang tampil. */
    public function export(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'qr-bungkus');
        $query = $this->filtered($request)->with(['outlet', 'participant', 'claim']);

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Kode QR', 'Warung', 'Batch', 'Status', 'Peserta ID', 'Peserta', 'Klaim ID', 'Kode klaim', 'Dipakai']);
            $query->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $p) {
                    fputcsv($out, [$p->id, $p->code, $p->outlet?->code, $p->batch, ['used' => 'Terpakai', 'reserved' => 'Sudah dipindai'][$p->status] ?? 'Belum dipakai',
                        $p->participant_id, $p->participant?->name, $p->claim_id, $p->claim?->claim_code, $p->used_at?->format('Y-m-d H:i')]);
                }
            });
            fclose($out);
        }, 'qr-bungkus.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * QR yang belum dipakai untuk diunduh (satu warung lewat ?warung=, atau semua warung). Gambar dan ZIP dibuat di
     * browser; server mengirim kode beserta nomor urut tetap per warung (urutan dibuat), untuk keterangan di bawah QR.
     * Dibatasi seperti export dan dicatat di log.
     */
    public function download(Request $request): JsonResponse
    {
        $outlets = Outlet::whereNull('archived_at')->orderBy('code')
            ->when($request->query('warung'), fn ($q, $id) => $q->whereKey((int) $id))->get(['id', 'code', 'name']);
        abort_if($outlets->isEmpty(), 404);
        ExportGuard::authorizeAndLog($request, 'qr-bungkus-'.($request->query('warung') ? $outlets->first()->code : 'semua'));
        $codes = PackCode::whereIn('outlet_id', $outlets->pluck('id'))->orderBy('id')->get(['outlet_id', 'code', 'status'])->groupBy('outlet_id');

        return response()->json([
            'outlets' => $outlets->map(fn (Outlet $o) => [
                'code' => $o->code,
                'name' => $o->name,
                'codes' => ($codes[$o->id] ?? collect())->values()
                    ->map(fn (PackCode $p, int $i) => ['no' => $i + 1, 'code' => $p->code, 'unused' => $p->status === 'unused'])
                    ->where('unused', true)->map(fn ($p) => ['no' => $p['no'], 'code' => $p['code']])->values(),
            ])->filter(fn ($o) => $o['codes']->isNotEmpty())->values(),
        ]);
    }

    /** Cari, filter warung/status, dan urutan; sama untuk tabel dan export. */
    private function filtered(Request $request): Builder
    {
        $q = trim((string) $request->query('q'));
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        return PackCode::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('code', 'like', "%{$q}%")
                ->orWhereHas('participant', fn ($p) => $p->where('name', 'like', "%{$q}%"))
                ->orWhereHas('claim', fn ($c) => $c->where('claim_code', 'like', "%{$q}%"))))
            ->when($request->query('warung'), fn ($w, $id) => $w->where('outlet_id', $id))
            ->when(in_array($request->query('status'), ['unused', 'reserved', 'used'], true), fn ($w) => $w->where('status', $request->query('status')))
            ->orderBy(match ((string) $request->query('sort')) {
                'code' => 'code',
                'outlet' => Outlet::select('code')->whereColumn('outlets.id', 'pack_codes.outlet_id'),
                'status' => 'status',
                default => 'used_at',
            }, $dir)->orderBy('pack_codes.id', $dir);
    }
}
