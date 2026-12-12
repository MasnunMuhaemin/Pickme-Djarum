<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\PackCode;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\PartnerPayout;
use App\Models\Setting;
use App\Models\Slot;
use App\Models\Voucher;
use App\Models\VoucherType;
use App\Services\SlotPrizeService;
use App\Support\ActivityLogger;
use App\Support\ExportGuard;
use App\Support\GeoPoint;
use App\Support\Mask;
use App\Support\Waktu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A6 Master data: jenis voucher (skema B, nilai penukaran, jumlah), titik, dan area. Perubahan tercatat.
 * Titik baru otomatis mendapat alamat QR dan 25 slot.
 */
class MasterDataController extends Controller
{
    public const FULFILLMENTS = ['mitra' => 'Mitra', 'agregator' => 'Token listrik', 'kuota' => 'Pulsa via mitra', 'tunai' => 'Bensin tunai'];

    /** Menu lama Master data dibuka ke langkah pertama, Area. */
    /** Master data (desain): urutan isi data program, dari area sampai generator kode dan QR warung. */
    public function index(SlotPrizeService $prizes): Response
    {
        $outlets = Outlet::count();

        return Inertia::render('admin/master-data', [
            'stock' => $prizes->stock(),
            'counts' => [
                'areas' => Area::count(),
                'types' => VoucherType::count(),
                'partners' => Partner::where('type', '!=', 'outlet')->count(),
                'outlets' => $outlets,
                'qrTested' => Outlet::whereNotNull('qr_tested_at')->count(),
                'slots' => Slot::count(),
            ],
            'generatorRunAt' => Setting::get('generator_run_at'),
            'locked' => (bool) Setting::get('generator_run_at') || Slot::exists(),
        ]);
    }

    /** Warung (desain): ringkasan, tabel warung dengan slot terpakai, status, dan QR. */
    public function warung(Request $request): Response
    {
        $counts = Slot::query()->selectRaw("board_id, count(*) as total, sum(case when status = 'used' then 1 else 0 end) as used")
            ->groupBy('board_id')->get()->keyBy('board_id');
        $usedQr = Claim::distinct()->pluck('outlet_id')->flip();
        // Sisa QR bungkus rokok per warung (kode yang belum dipakai klaim).
        $packLeft = PackCode::where('status', 'unused')->selectRaw('outlet_id, count(*) as n')->groupBy('outlet_id')->pluck('n', 'outlet_id');
        $showArchive = $request->query('arsip') === '1';
        $outlets = Outlet::with(['areas', 'voucherTypes', 'board', 'area', 'partner'])
            ->when(! $showArchive, fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('code')->get();

        return Inertia::render('admin/master-warung', [
            'arsip' => $showArchive,
            'stats' => [
                'active' => $outlets->filter(fn (Outlet $o) => $o->status === 'active' && ($counts[$o->board?->id]->total ?? 0) > 0)->count(),
                'paused' => $outlets->where('status', '!=', 'active')->count(),
                'emptySlots' => Slot::where('status', '!=', 'used')->count(),
                'qrUsed' => $outlets->filter(fn (Outlet $o) => $usedQr->has($o->id))->count(),
                'total' => $outlets->count(),
                'hadiah' => Slot::count(),
            ],
            'outlets' => $outlets->map(fn (Outlet $o) => [
                'id' => $o->id,
                'code' => $o->code,
                'name' => $o->name,
                'area' => $o->area?->name,
                'owner' => $o->partner?->name,
                'used' => (int) ($counts[$o->board?->id]->used ?? 0),
                'total' => (int) ($counts[$o->board?->id]->total ?? 0),
                'remaining' => max(0, (int) ($counts[$o->board?->id]->total ?? 0) - (int) ($counts[$o->board?->id]->used ?? 0)),
                'pack_left' => (int) ($packLeft[$o->id] ?? 0),
                'empty' => ($counts[$o->board?->id]->total ?? 0) === 0,
                'active' => $o->status === 'active',
                'archived' => $o->archived_at !== null,
                'account' => $o->partner ? ($o->partner->status === 'active' ? 'Aktif' : 'Nonaktif') : 'Belum ada',
                // QR dianggap teruji setelah ada klaim pertama dari warung ini.
                'qr_used' => $usedQr->has($o->id),
                'qr_tested' => Waktu::wib($o->qr_tested_at, 'd/m H:i'),
                'location' => $o->lat !== null ? "{$o->lat}, {$o->lng}" : '',
                'whatsapp' => $o->whatsapp,
                'wa' => Mask::waLink($o->whatsapp, "Halo {$o->name}, ini admin PICKME."),
                'qr' => route('qr.outlet', $o->code),
                'area_ids' => $o->areas->pluck('id'),
                'areas' => $o->areas->pluck('name'),
                'voucher_type_ids' => $o->voucherTypes->pluck('id'),
                'voucher_types' => $o->voucherTypes->pluck('name'),
            ]),
            'areas' => $this->areaOptions(),
            'voucherTypes' => VoucherType::with('partner')->orderBy('name')->get()->map(fn (VoucherType $t) => [
                'id' => $t->id,
                'name' => $t->name.' · '.($t->partner?->name ?? $t->partner_label ?? '-').' · Rp'.number_format($t->value, 0, ',', '.'),
            ]),
        ]);
    }

    /** Ubah isi papan (desain): jumlah tiap jenis voucher, merchandise, dan limited edition yang dibagi generator. */
    public function isiPapan(SlotPrizeService $prizes): Response
    {
        $used = Slot::whereNotNull('voucher_type_id')->selectRaw('voucher_type_id, count(*) as n')->groupBy('voucher_type_id')->pluck('n', 'voucher_type_id');

        return Inertia::render('admin/isi-papan', [
            'stock' => $prizes->stock(),
            'locked' => (bool) Setting::get('generator_run_at') || Slot::exists(),
            'placed' => ['merch' => Slot::where('prize_type', 'merch')->count(), 'limited' => Slot::where('prize_type', 'limited')->count()],
            'types' => VoucherType::with('partner')->orderBy('name')->get()->map(fn (VoucherType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'partner' => $t->partner?->name ?? $t->partner_label,
                'fulfillment' => $t->fulfillment,
                'value' => $t->value,
                'quantity' => $t->quantity,
                'placed' => (int) ($used[$t->id] ?? 0),
            ]),
        ]);
    }

    public function saveIsiPapan(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'merch' => ['required', 'integer', 'min:0'],
            'limited' => ['required', 'integer', 'min:0'],
            'quantities' => ['array'],
            'quantities.*' => ['integer', 'min:0'],
        ]);
        DB::transaction(function () use ($data, $request) {
            Setting::put('stock_merch', (int) $data['merch']);
            Setting::put('stock_limited', (int) $data['limited']);
            foreach ($data['quantities'] ?? [] as $id => $qty) {
                VoucherType::whereKey($id)->update(['quantity' => (int) $qty]);
            }
            ActivityLogger::log('board.stock_updated', 'settings', null, ['merch' => $data['merch'], 'limited' => $data['limited']], $request->user());
        });

        return back()->with('status', 'Isi board disimpan.');
    }

    /** Semua QR warung dalam satu halaman untuk diunduh atau dicetak. */
    public function qr(Request $request): Response
    {
        $usedQr = Claim::distinct()->pluck('outlet_id')->flip();

        return Inertia::render($request->routeIs('admin.master-data.warung.qr.cetak') ? 'admin/qr-cetak' : 'admin/qr-warung', [
            'outlets' => Outlet::with('area')->orderBy('code')->get()->map(fn (Outlet $o) => [
                'code' => $o->code,
                'name' => $o->name,
                'area' => $o->area?->name,
                'qr' => route('qr.outlet', $o->code),
                'qr_used' => $usedQr->has($o->id),
                'qr_tested' => Waktu::wib($o->qr_tested_at, 'd/m H:i'),
            ]),
        ]);
    }

    /** Ekspor CSV daftar warung. */
    public function exportOutlets(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'warung');

        // Filter sama dengan tabel Warung (cari, area, status, akun, arsip) supaya CSV sama dengan yang terlihat.
        $q = trim((string) $request->query('q'));
        $area = (int) $request->query('area');
        $outlets = Outlet::with(['area', 'board.slots', 'partner'])
            ->when($request->query('arsip') !== '1', fn ($w) => $w->whereNull('archived_at'))
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('code', 'like', "%{$q}%")->orWhere('name', 'like', "%{$q}%")
                ->orWhereHas('areas', fn ($a) => $a->where('name', 'like', "%{$q}%"))))
            ->when($area, fn ($w) => $w->where(fn ($w) => $w->where('area_id', $area)->orWhereHas('areas', fn ($a) => $a->where('areas.id', $area))))
            ->when($request->query('status') === 'aktif', fn ($w) => $w->where('status', 'active'))
            ->when($request->query('status') === 'dijeda', fn ($w) => $w->where('status', '!=', 'active'))
            ->when($request->query('akun') === 'ada', fn ($w) => $w->whereHas('partner'))
            ->when($request->query('akun') === 'belum', fn ($w) => $w->whereDoesntHave('partner'))
            ->orderBy('code')->get();
        // Urutan sama dengan kolom yang disortir di tabel (?sort=&dir=).
        $usedQr = Claim::distinct()->pluck('outlet_id')->flip();
        $used = fn (Outlet $o) => $o->board?->slots->where('status', 'used')->count() ?? 0;
        $key = match ((string) $request->query('sort')) {
            'code' => fn (Outlet $o) => $o->code,
            'name' => fn (Outlet $o) => mb_strtolower($o->name),
            'owner' => fn (Outlet $o) => mb_strtolower($o->partner?->name ?? "\u{10FFFF}"),
            'area' => fn (Outlet $o) => mb_strtolower($o->area?->name ?? "\u{10FFFF}"),
            'used' => $used,
            'remaining' => fn (Outlet $o) => ($o->board?->slots->count() ?? 0) - $used($o),
            'qr' => fn (Outlet $o) => $usedQr->has($o->id) ? 1 : 0,
            'pack' => fn (Outlet $o) => PackCode::where('outlet_id', $o->id)->where('status', 'unused')->count(),
            'account' => fn (Outlet $o) => $o->partner ? ($o->partner->status === 'active' ? 'Aktif' : 'Nonaktif') : 'Belum ada',
            'status' => fn (Outlet $o) => $o->archived_at ? 2 : ($o->status === 'active' ? 0 : 1),
            default => null,
        };
        if ($key) {
            $outlets = ($request->query('dir') === 'desc' ? $outlets->sortByDesc($key) : $outlets->sortBy($key))->values();
        }

        return response()->streamDownload(function () use ($outlets) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Titik', 'Nama warung', 'WhatsApp', 'Area', 'Latitude', 'Longitude', 'Status', 'Kotak terpakai', 'Total kotak', 'Alamat QR']);
            foreach ($outlets as $o) {
                $slots = $o->board?->slots ?? collect();
                fputcsv($out, [$o->id, $o->code, $o->name, $o->whatsapp, $o->area?->name, $o->lat, $o->lng,
                    $o->status === 'active' ? 'Aktif' : 'Dijeda', $slots->where('status', 'used')->count(), $slots->count(), route('qr.outlet', $o->code)]);
            }
            fclose($out);
        }, 'warung.csv', ['Content-Type' => 'text/csv']);
    }

    /** Export seluruh mitra (termasuk akun warung) dengan jumlah penukaran dan status pembayaran. */
    public function exportPartners(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'mitra');

        // Filter sama dengan tabel Mitra: tab (?jenis=warung|mitra), jenis mitra, status, cari, arsip.
        $q = trim((string) $request->query('q'));
        $query = Partner::with(['area', 'voucherTypes', 'outlet'])
            ->when($request->query('arsip') !== '1', fn ($w) => $w->whereNull('archived_at'))
            ->when($request->query('jenis') === 'warung', fn ($w) => $w->where('type', 'outlet'))
            ->when($request->query('jenis') === 'mitra', fn ($w) => $w->where('type', '!=', 'outlet'))
            ->when(in_array($request->query('tipe'), ['umum', 'kuota'], true), fn ($w) => $w->where('type', $request->query('tipe')))
            ->when($request->query('status') === 'aktif', fn ($w) => $w->where('status', 'active'))
            ->when($request->query('status') === 'nonaktif', fn ($w) => $w->where('status', '!=', 'active'))
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('whatsapp', 'like', "%{$q}%")
                ->orWhereHas('outlet', fn ($o) => $o->where('name', 'like', "%{$q}%")->orWhere('code', 'like', "%{$q}%"))))
            ->orderBy('name');
        $partners = $query->get();
        $redeemed = Voucher::whereIn('partner_id', $partners->pluck('id'))->whereNotNull('redeemed_at')->get()->groupBy('partner_id');
        $payouts = PartnerPayout::whereIn('partner_id', $partners->pluck('id'))->orderBy('week_start')->get()->keyBy('partner_id');
        // Urutan sama dengan kolom yang disortir di tabel (?sort=&dir=).
        $key = match ((string) $request->query('sort')) {
            'name' => fn (Partner $p) => mb_strtolower($p->type === 'outlet' ? ($p->outlet?->name ?? $p->name) : $p->name),
            'login' => fn (Partner $p) => $p->last_login_at?->timestamp ?? -1,
            'redeemed' => fn (Partner $p) => ($redeemed[$p->id] ?? collect())->count(),
            'value' => fn (Partner $p) => ($redeemed[$p->id] ?? collect())->sum(fn ($v) => $v->amount()),
            'payout' => fn (Partner $p) => $payouts[$p->id]->status ?? 'menunggu_bayar',
            'status' => fn (Partner $p) => $p->archived_at ? 2 : ($p->status === 'active' ? 0 : 1),
            default => null,
        };
        if ($key) {
            $partners = ($request->query('dir') === 'desc' ? $partners->sortByDesc($key) : $partners->sortBy($key))->values();
        }

        return response()->streamDownload(function () use ($partners, $redeemed) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Nama', 'Jenis', 'WhatsApp', 'Alamat', 'Link Maps', 'Latitude', 'Longitude', 'Area ID',
                'Jenis voucher', 'Status', 'Ada PIN', 'Terakhir masuk', 'Voucher ditukar', 'Nominal']);
            $partners->chunk(500)->each(function ($rows) use ($out, $redeemed) {
                foreach ($rows as $p) {
                    $done = $redeemed[$p->id] ?? collect();
                    fputcsv($out, [
                        $p->id, $p->name, $p->type, $p->whatsapp, $p->address, $p->maps_url, $p->lat, $p->lng, $p->area_id,
                        $p->voucherTypes->pluck('name')->implode('; '), $p->status, $p->pin_hash ? 'Ya' : 'Tidak',
                        Waktu::wib($p->last_login_at, 'Y-m-d H:i'), $done->count(), $done->sum(fn ($v) => $v->amount()),
                    ]);
                }
            });
            fclose($out);
        }, 'mitra.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function area(): Response
    {
        return Inertia::render('admin/master-area', [
            'areas' => Area::withCount('coveringOutlets')->orderBy('name')->get()->map(fn (Area $a) => [
                'id' => $a->id, 'name' => $a->name, 'delivery' => (bool) $a->is_delivery_area, 'active' => (bool) $a->active,
                'outlets' => $a->covering_outlets_count,
                'location' => $a->lat !== null ? "{$a->lat}, {$a->lng}" : '',
                'lat' => $a->lat !== null ? (string) (float) $a->lat : '',
                'lng' => $a->lng !== null ? (string) (float) $a->lng : '',
                'radius' => $a->radius_m !== null ? (string) $a->radius_m : '',
            ]),
        ]);
    }

    public function mitra(Request $request): Response
    {
        $showArchive = $request->query('arsip') === '1';

        return Inertia::render('admin/master-mitra', [
            'arsip' => $showArchive,
            'partners' => Partner::with(['outlet', 'voucherTypes'])->withCount('voucherTypes')
                ->when(! $showArchive, fn ($q) => $q->whereNull('archived_at'))
                ->orderBy('name')->get()->map(fn (Partner $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'kind' => $p->type,
                    'outlet' => $p->outlet ? "{$p->outlet->code} · {$p->outlet->name}" : null,
                    'whatsapp' => $p->whatsapp,
                    'wa' => Mask::waLink($p->whatsapp, "Halo {$p->name}, ini admin PICKME."),
                    'active' => $p->status === 'active',
                    'archived' => $p->archived_at !== null,
                    'has_pin' => (bool) $p->pin_hash,
                    'types' => $p->voucher_types_count,
                    'type_names' => $p->voucherTypes->pluck('name')->implode(', '),
                    'redeemed' => Voucher::where('partner_id', $p->id)->whereNotNull('redeemed_at')->count(),
                    'redeemed_value' => (int) Voucher::where('partner_id', $p->id)->whereNotNull('redeemed_at')->get()->sum(fn ($v) => $v->amount()),
                    'payout' => PartnerPayout::where('partner_id', $p->id)->latest('week_start')->value('status') ?? 'menunggu_bayar',
                    'address' => $p->address,
                    'maps_url' => $p->maps_url,
                    'location' => $p->lat !== null ? "{$p->lat}, {$p->lng}" : '',
                    'last_login' => $p->last_login_at
                        ? ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'][$p->last_login_at->dayOfWeek].', '.Waktu::wib($p->last_login_at, 'd/m H:i')
                        : null,
                    // Nilai mentah untuk mengurutkan kolom "Terakhir masuk" (teks tanggal tidak bisa diurutkan).
                    'last_login_ts' => $p->last_login_at?->timestamp,
                ]),
            // Warung yang belum punya akun, untuk form tambah akun warung.
            'freeOutlets' => Outlet::whereNotIn('id', Partner::whereNotNull('outlet_id')->pluck('outlet_id'))->orderBy('code')->get()
                ->map(fn (Outlet $o) => ['id' => $o->id, 'name' => "{$o->code} · {$o->name}"]),
        ]);
    }

    public function jenisVoucher(): Response
    {
        $types = VoucherType::with(['partner', 'outlets'])->orderBy('id')->get();
        $outletsWithChoice = DB::table('outlet_voucher_type')->distinct()->pluck('outlet_id');
        // Warung tanpa pilihan memakai semua jenis, jadi ikut dihitung untuk tiap jenis.
        $openOutlets = Outlet::whereNotIn('id', $outletsWithChoice)->orderBy('code')->pluck('code');
        $onBoard = app(SlotPrizeService::class)->onBoard();

        return Inertia::render('admin/master-voucher', [
            'types' => $types->map(fn (VoucherType $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'partner_id' => $t->partner_id,
                'partner' => $t->partner?->name ?? $t->partner_label,
                'partner_label' => $t->partner_label,
                'outlets' => $t->outlets->pluck('code')->merge($openOutlets)->unique()->sort()->values(),
                'value' => $t->value,
                'quantity' => $t->quantity,
                // Kotak di papan yang berisi jenis ini; null sebelum generator dijalankan (semua jenis ikut saat itu).
                'on_board' => Slot::exists() ? (int) ($onBoard[$t->id] ?? 0) : null,
                'fulfillment' => $t->fulfillment,
                'fulfillment_label' => self::FULFILLMENTS[$t->fulfillment] ?? $t->fulfillment,
            ]),
            'summary' => $this->summary($types),
            // Akun warung tidak punya jenis voucher sendiri: voucher warung dan galon ditukar di warung titik.
            'partners' => Partner::where('type', '!=', 'outlet')->orderBy('name')->get(['id', 'name']),
            'fulfillments' => collect(self::FULFILLMENTS)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values(),
            'outletCodes' => Outlet::orderBy('code')->pluck('code'),
            'outletNames' => Outlet::pluck('name', 'code'),
        ]);
    }

    private function areaOptions()
    {
        return Area::orderBy('name')->get(['id', 'name']);
    }

    public function storeType(Request $request): RedirectResponse
    {
        $type = VoucherType::create($this->validated($request));
        ActivityLogger::log('master.voucher_type', 'voucher_type', $type->id, ['action' => 'create', 'name' => $type->name], $request->user());

        return back()->with('status', Slot::exists()
            ? "Jenis voucher {$type->name} ditambahkan, tapi belum masuk board. Bagikan lewat Generator > Bagikan ke board."
            : "Jenis voucher {$type->name} ditambahkan.");
    }

    public function updateType(Request $request, VoucherType $voucherType): RedirectResponse
    {
        $before = $voucherType->only(['name', 'value', 'quantity']);
        $voucherType->update($this->validated($request));
        ActivityLogger::log('master.voucher_type', 'voucher_type', $voucherType->id, ['action' => 'update', 'from' => $before, 'to' => $voucherType->only(['name', 'value', 'quantity'])], $request->user());
        // Mitra bisa berganti area: slot kosong yang jadi salah area diisi ulang.
        // Jenis pemenuhan bisa berubah: slot kosong yang jadi tidak cocok diisi ulang.
        app(SlotPrizeService::class)->fixOutletMismatch();

        return back()->with('status', "Jenis voucher {$voucherType->name} diperbarui.");
    }

    public function destroyType(Request $request, VoucherType $voucherType): RedirectResponse
    {
        ActivityLogger::log('master.voucher_type', 'voucher_type', $voucherType->id, ['action' => 'delete', 'name' => $voucherType->name], $request->user());
        $voucherType->delete();
        app(SlotPrizeService::class)->fillMissing();

        return back()->with('status', 'Jenis voucher dihapus.');
    }

    /** Arsipkan atau kembalikan mitra. */
    public function toggleArchivePartner(Request $request, Partner $partner): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $archive = $partner->archived_at === null;
        $partner->update(['archived_at' => $archive ? now() : null]);
        ActivityLogger::log('master.partner_archive', 'partner', $partner->id, ['archived' => $archive], $request->user());

        return back()->with('status', $archive ? "Mitra {$partner->name} diarsipkan." : "Mitra {$partner->name} dikembalikan.");
    }

    /** Arsipkan atau kembalikan warung. Warung terarsip tetap di database dan tidak tampil di tabel utama. */
    public function toggleArchiveOutlet(Request $request, Outlet $outlet): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $archive = $outlet->archived_at === null;
        $outlet->update(['archived_at' => $archive ? now() : null]);
        ActivityLogger::log('master.outlet_archive', 'outlet', $outlet->id, ['archived' => $archive, 'code' => $outlet->code], $request->user());

        return back()->with('status', $archive ? "Warung {$outlet->code} diarsipkan." : "Warung {$outlet->code} dikembalikan.");
    }

    /** Titik baru otomatis mendapat alamat QR (/KODE) dan papan 25 slot A1 sampai E5 dengan kode acak. */
    /** Aturan isian warung: banyak area kos (minimal satu) dan jenis voucher untuk papannya (boleh kosong = semua). */
    private function outletRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'whatsapp' => ['required', 'regex:/^08[0-9]{8,11}$/'],
            'area_ids' => ['required', 'array', 'min:1'],
            'area_ids.*' => ['integer', 'exists:areas,id'],
            'voucher_type_ids' => ['array'],
            'voucher_type_ids.*' => ['integer', 'exists:voucher_types,id'],
            // Titik peta peserta: "lat, lng" atau tautan Google Maps yang memuat koordinat.
            'location' => ['nullable', 'string', 'max:500', function ($attribute, $value, $fail) {
                if ($value && ! GeoPoint::parse($value)) {
                    $fail('Titik peta tidak dikenali. Tempel koordinat dari Google Maps, mis. -6.9733, 107.6301.');
                }
            }],
        ];
    }

    /**
     * Latitude, longitude, dan radius (meter) area dari isian admin. Lat dan lng diisi berdua atau dikosongkan berdua.
     *
     * @return array{lat: ?float, lng: ?float, radius_m: ?int}
     */
    private static function areaCircle(Request $request): array
    {
        $data = $request->validate([
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'radius' => ['nullable', 'integer', 'min:10', 'max:20000'],
        ], [
            'lat.required_with' => 'Isi latitude juga.',
            'lng.required_with' => 'Isi longitude juga.',
            'lat.numeric' => 'Latitude berupa angka, mis. -6.9755.',
            'lat.between' => 'Latitude antara -90 dan 90.',
            'lng.numeric' => 'Longitude berupa angka, mis. 107.6262.',
            'lng.between' => 'Longitude antara -180 dan 180.',
            'radius.integer' => 'Radius berupa angka meter tanpa koma.',
            'radius.min' => 'Radius minimal 10 meter.',
            'radius.max' => 'Radius maksimal 20.000 meter.',
        ]);

        return [
            'lat' => isset($data['lat']) ? (float) $data['lat'] : null,
            'lng' => isset($data['lng']) ? (float) $data['lng'] : null,
            'radius_m' => isset($data['radius']) ? (int) $data['radius'] : null,
        ];
    }

    /** @return array{lat: ?float, lng: ?float} */
    private static function coordinates(?string $location): array
    {
        $point = GeoPoint::parse($location);

        return ['lat' => $point['lat'] ?? null, 'lng' => $point['lng'] ?? null];
    }

    private const OUTLET_MESSAGES = [
        'code.regex' => 'Kode warung: satu huruf dan dua angka, mis. W21.',
        'code.unique' => 'Kode warung sudah dipakai.',
        'whatsapp.required' => 'Isi nomor WhatsApp warung.',
        'whatsapp.regex' => 'Nomor WhatsApp diawali 08, 10 sampai 13 angka.',
        'area_ids.required' => 'Pilih minimal satu area kos.',
        'area_ids.min' => 'Pilih minimal satu area kos.',
    ];

    public function storeOutlet(Request $request, SlotPrizeService $prizes): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Za-z][0-9]{2}$/', 'unique:outlets,code'],
            ...$this->outletRules(),
        ], self::OUTLET_MESSAGES);
        $code = strtoupper($data['code']);

        $outlet = $prizes->createOutlet($code, $data['name'], array_map('intval', $data['area_ids']), array_map('intval', $data['voucher_type_ids'] ?? []));
        $outlet->update(['whatsapp' => $data['whatsapp'], ...self::coordinates($data['location'] ?? null)]);
        // Setelah generator terkunci, warung baru langsung diisi dari sisa stok supaya tidak jadi papan 0/0.
        if (Setting::get('generator_run_at') || Slot::exists()) {
            $prizes->fillEmptyBoards();
        }
        ActivityLogger::log('master.outlet_created', 'outlet', $outlet->id, ['code' => $code], $request->user());

        return back()->with('status', "Warung {$code} ditambahkan dengan 25 kotak. Alamat QR: ".route('qr.outlet', $code));
    }

    /** Ubah warung: nama, area kos, dan jenis voucher papannya. Slot kosong yang jenisnya tidak dipilih lagi diisi ulang. */
    public function updateOutlet(Request $request, Outlet $outlet, SlotPrizeService $prizes): RedirectResponse
    {
        $data = $request->validate($this->outletRules(), self::OUTLET_MESSAGES);
        $areaIds = array_map('intval', $data['area_ids']);
        $typeIds = array_map('intval', $data['voucher_type_ids'] ?? []);
        $before = ['areas' => $outlet->areas()->pluck('areas.id')->all(), 'voucher_types' => $outlet->voucherTypes()->pluck('voucher_types.id')->all()];

        $outlet->update(['name' => $data['name'], 'whatsapp' => $data['whatsapp'], 'area_id' => $areaIds[0], ...self::coordinates($data['location'] ?? null)]);
        $outlet->areas()->sync($areaIds);
        $outlet->voucherTypes()->sync($typeIds);
        // Akun warung ikut nama dan area utamanya, supaya voucher menampilkan nama warung yang sama.
        Partner::where('outlet_id', $outlet->id)->update(['name' => $outlet->name, 'area_id' => $outlet->area_id]);
        $fixed = $prizes->fixOutletMismatch($outlet->id);
        ActivityLogger::log('master.outlet_updated', 'outlet', $outlet->id, [
            'from' => $before, 'to' => ['areas' => $areaIds, 'voucher_types' => $typeIds], 'slots_refilled' => $fixed,
        ], $request->user());

        return back()->with('status', "Warung {$outlet->code} diperbarui.".($fixed ? " {$fixed} kotak kosong diisi ulang." : ''));
    }

    /** Titik tengah dan radius area kos untuk lingkaran area di CMS Peta. Kosong = lingkaran area tidak tampil. */
    public function updateAreaPoint(Request $request, Area $area): RedirectResponse
    {
        $area->update(self::areaCircle($request));
        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'point', 'name' => $area->name], $request->user());

        return back()->with('status', "Titik area {$area->name} diperbarui.");
    }

    /** Ubah nama area kos. */
    public function updateArea(Request $request, Area $area): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $data = $request->validate(['name' => ['required', 'string', 'max:60', Rule::unique('areas', 'name')->ignore($area->id)]]);
        $before = $area->name;
        $area->update([...$data, ...self::areaCircle($request)]);
        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'rename', 'from' => $before, 'to' => $data['name']], $request->user());

        return back()->with('status', "Area {$area->name} diperbarui.");
    }

    /** Aktif/nonaktifkan area tanpa menghapus datanya. */
    public function toggleAreaActive(Request $request, Area $area): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $area->update(['active' => ! $area->active]);
        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'active', 'active' => $area->active], $request->user());

        return back()->with('status', "Area {$area->name}: ".($area->active ? 'diaktifkan' : 'dinonaktifkan').'.');
    }

    public function storeArea(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60', 'unique:areas,name'], 'delivery' => ['boolean']]);
        $area = Area::create(['name' => $data['name'], 'is_delivery_area' => (bool) ($data['delivery'] ?? false), ...self::areaCircle($request)]);
        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'create', 'name' => $area->name], $request->user());

        return back()->with('status', "Area {$area->name} ditambahkan.");
    }

    public function toggleDelivery(Request $request, Area $area): RedirectResponse
    {
        $area->update(['is_delivery_area' => ! $area->is_delivery_area]);
        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'delivery', 'delivery' => $area->is_delivery_area], $request->user());

        return back()->with('status', "Area {$area->name}: ".($area->is_delivery_area ? 'termasuk' : 'bukan').' area pengiriman.');
    }

    /** Hapus area kos. Area yang masih dipakai warung, peserta, atau mitra tidak boleh dihapus. */
    public function destroyArea(Request $request, Area $area): RedirectResponse
    {
        $used = Outlet::where('area_id', $area->id)->count()
            + Participant::where('area_id', $area->id)->count()
            + Partner::where('area_id', $area->id)->count();
        if ($used > 0) {
            return back()->withErrors(['area' => "Area {$area->name} masih dipakai {$used} data. Pindahkan dulu sebelum menghapus."]);
        }

        ActivityLogger::log('master.area', 'area', $area->id, ['action' => 'delete', 'name' => $area->name], $request->user());
        // Baris area_outlet ikut terhapus oleh foreign key cascadeOnDelete.
        $area->delete();

        return back()->with('status', "Area {$area->name} dihapus.");
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'partner_id' => ['nullable', 'exists:partners,id'],
            'partner_label' => ['nullable', 'string', 'max:80'],
            'value' => ['required', 'integer', 'min:0', 'max:10000000'],
            'quantity' => ['required', 'integer', 'min:0', 'max:100000'],
            'fulfillment' => ['required', Rule::in(array_keys(self::FULFILLMENTS))],
        ], ['name.required' => 'Isi nama jenis voucher.', 'value.required' => 'Isi nilai penukaran.', 'quantity.required' => 'Isi jumlah.']);
    }

    private function summary($types): string
    {
        $by = $types->groupBy('fulfillment')->map->sum('quantity');

        return collect(self::FULFILLMENTS)->map(fn ($label, $key) => ($by[$key] ?? 0) > 0 ? "{$label} {$by[$key]}" : null)->filter()->implode(' · ');
    }
}
