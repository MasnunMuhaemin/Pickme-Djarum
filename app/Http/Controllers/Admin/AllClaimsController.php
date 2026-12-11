<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\Voucher;
use App\Support\ClaimFlags;
use App\Support\ExportGuard;
use App\Support\Mask;
use App\Support\Waktu;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Tabel lengkap klaim dan voucher lintas peserta, warung, mitra, dan foto bukti. */
class AllClaimsController extends Controller
{
    private const STATUSES = ['approved' => 'Disetujui', 'draft' => 'Menunggu', 'rejected' => 'Ditolak'];

    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q'));
        $status = (string) $request->query('status');
        $from = $request->query('dari');
        $to = $request->query('sampai');

        $claims = $this->sorted($this->filtered($request), $request)->paginate(25)->withQueryString();

        return Inertia::render('admin/semua-klaim', [
            'claims' => $claims->through(fn (Claim $c) => $this->claimRow($c)),
            'filters' => [
                'q' => $q, 'status' => $status, 'dari' => $from, 'sampai' => $to,
                'warung' => (string) $request->query('warung'), 'mitra' => (string) $request->query('mitra'),
                'area' => (string) $request->query('area'), 'hadiah' => (string) $request->query('hadiah'),
                'sort' => (string) $request->query('sort'), 'dir' => (string) $request->query('dir'),
            ],
            'options' => [
                'outlets' => Outlet::orderBy('code')->get(['id', 'code', 'name']),
                'partners' => Partner::orderBy('name')->get(['id', 'name']),
                'areas' => Area::orderBy('name')->get(['id', 'name']),
                'statuses' => self::STATUSES,
                'gifts' => ['voucher' => 'Voucher', 'merchandise' => 'Merchandise', 'limited_edition' => 'Limited edition'],
            ],
            'pagination' => ['current' => $claims->currentPage(), 'last' => $claims->lastPage(), 'total' => $claims->total()],
        ]);
    }

    /** Halaman detail satu klaim: semua data, foto bungkus, foto bukti tukar mitra, dan tautan ke data terkait. */
    public function show(Claim $claim): Response
    {
        $claim->load(['participant', 'outlet', 'slot', 'voucher.partner', 'voucher.voucherType', 'photo', 'gifts', 'packCode']);

        return Inertia::render('admin/klaim-detail', [
            'claim' => $this->claimRow($claim),
            'statusLabel' => self::STATUSES[$claim->status] ?? $claim->status,
        ]);
    }

    /** Satu klaim dalam bentuk yang sama untuk tabel dan halaman detail. */
    private function claimRow(Claim $c): array
    {
        return [
            'id' => $c->id,
            'code' => $c->claim_code,
            'at' => Waktu::wib($c->submitted_at ?? $c->created_at),
            'participant_id' => $c->participant_id,
            'participant' => $c->participant?->name ?? '-',
            'whatsapp' => Mask::forAdmin($c->participant?->whatsapp),
            'outlet_id' => $c->outlet_id,
            'outlet_code' => $c->outlet?->code,
            'outlet' => $c->outlet ? "{$c->outlet->code} · {$c->outlet->name}" : '-',
            'slot' => $c->slot?->position,
            'pack_code' => $c->packCode?->code,
            'reward' => $c->voucher
                ? ($c->voucher->voucherType?->name ?? ucfirst($c->voucher->type))
                : match ($c->gifts->firstWhere('type', '!=', 'mystery_pack')?->type) {
                    'merchandise' => 'Merchandise',
                    'limited_edition' => 'Limited edition',
                    default => '-',
                },
            'value' => $c->voucher ? $c->voucher->amount() : null,
            'voucher_code' => $c->voucher?->code,
            'status' => $c->status,
            'flags' => ClaimFlags::labels($c->flags()),
            'partner_id' => $c->voucher?->partner_id,
            'partner' => $c->voucher?->partner?->name ?? $c->voucher?->voucherType?->partner_label,
            'redeemed_at' => Waktu::wib($c->voucher?->redeemed_at),
            'photo_url' => $c->photo ? route('admin.antrean-foto.foto', $c) : null,
            'proof_url' => $c->voucher?->proof_path ? route('admin.mitra.bukti-tukar', $c->voucher) : null,
        ];
    }

    /** Export semua klaim (atau sesuai status/warung) dengan ID yang sama di seluruh export. */
    public function export(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'klaim');

        return response()->streamDownload(function () use ($request) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Klaim ID', 'Kode klaim', 'Waktu', 'Peserta ID', 'Peserta', 'WhatsApp', 'Warung ID', 'Warung',
                'Kotak', 'QR produk', 'Benefit', 'Nilai', 'Kode voucher', 'Status', 'Tanda', 'Mitra ID', 'Mitra', 'Waktu tukar',
                'Foto produk', 'Foto bukti']);
            $this->sorted($this->filtered($request), $request)->chunk(500, function ($claims) use ($out) {
                foreach ($claims as $c) {
                    fputcsv($out, [
                        $c->id, $c->claim_code, Waktu::wib($c->submitted_at ?? $c->created_at, 'Y-m-d H:i'),
                        $c->participant_id, $c->participant?->name, $c->participant?->whatsapp,
                        $c->outlet_id, $c->outlet?->code, $c->slot?->position, $c->packCode?->code,
                        $c->voucher?->voucherType?->name ?? $c->voucher?->type ?? 'Merchandise',
                        $c->voucher?->amount(), $c->voucher?->code, $c->status,
                        implode('; ', ClaimFlags::labels($c->flags())), $c->voucher?->partner_id,
                        $c->voucher?->partner?->name, Waktu::wib($c->voucher?->redeemed_at, 'Y-m-d H:i'),
                        $c->photo ? 'Ada' : 'Tidak ada', $c->voucher?->proof_path ? 'Ada' : 'Tidak ada',
                    ]);
                }
            });
            fclose($out);
        }, 'klaim.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Urutan kolom (?sort=&dir=), sama untuk tabel dan export. Default: klaim terbaru dulu. */
    private function sorted($query, Request $request)
    {
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $column = match ((string) $request->query('sort')) {
            'code' => 'claim_code',
            'status' => 'status',
            'participant' => Participant::select('name')->whereColumn('participants.id', 'claims.participant_id'),
            'outlet' => Outlet::select('code')->whereColumn('outlets.id', 'claims.outlet_id'),
            'value' => Voucher::select('value')->whereColumn('vouchers.claim_id', 'claims.id')->limit(1),
            'redeemed_at' => Voucher::select('redeemed_at')->whereColumn('vouchers.claim_id', 'claims.id')->limit(1),
            default => 'submitted_at',
        };

        return $query->orderBy($column, $dir)->orderBy('claims.id', $dir);
    }

    /** Filter yang sama untuk tabel dan export, supaya CSV selalu sama dengan yang terlihat. */
    private function filtered(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $status = (string) $request->query('status');
        $from = $request->query('dari');
        $to = $request->query('sampai');

        return Claim::query()
            ->with(['participant', 'outlet', 'slot', 'voucher.partner', 'voucher.voucherType', 'photo', 'gifts', 'packCode'])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('claim_code', 'like', "%{$q}%")
                ->orWhereHas('participant', fn ($p) => $p->where('name', 'like', "%{$q}%")->orWhere('whatsapp', 'like', "%{$q}%"))
                ->orWhereHas('voucher', fn ($v) => $v->where('code', 'like', "%{$q}%"))))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($request->query('warung'), fn ($query, $id) => $query->where('outlet_id', $id))
            ->when($request->query('mitra'), fn ($query, $id) => $query->whereHas('voucher', fn ($v) => $v->where('partner_id', $id)))
            ->when($request->query('area'), fn ($query, $id) => $query->whereHas('outlet', fn ($o) => $o->where('area_id', $id)))
            ->when($request->query('hadiah'), fn ($query, $kind) => $kind === 'voucher'
                ? $query->whereHas('voucher')
                : $query->whereHas('gifts', fn ($g) => $g->where('type', $kind)))
            ->when($from, fn ($query) => $query->where('submitted_at', '>=', Waktu::dayStart($from)))
            ->when($to, fn ($query) => $query->where('submitted_at', '<=', Waktu::dayEnd($to)));
    }
}
