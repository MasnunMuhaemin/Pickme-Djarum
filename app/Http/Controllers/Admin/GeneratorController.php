<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Board;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Slot;
use App\Models\VoucherType;
use App\Services\SlotPrizeService;
use App\Support\ActivityLogger;
use App\Support\Waktu;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Generator kode unik (desain Master data): membuat slot dan kode 6 karakter untuk semua papan dari stok master data.
 * Dijalankan sekali lalu terkunci; warung baru setelahnya diisi dari sisa stok lewat "Isi papan baru".
 */
class GeneratorController extends Controller
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private SlotPrizeService $prizes) {}

    public function index(): Response
    {
        $stock = $this->prizes->stock();
        $locked = $this->locked();
        $plan = SlotPrizeService::boardPlan($stock['boards'], $stock['merch'], $stock['limited']);
        if ($locked) {
            // Sudah dijalankan: tampilkan isi papan yang sebenarnya, bukan usulan dari master data.
            $byType = Slot::selectRaw('prize_type, count(*) as n')->groupBy('prize_type')->pluck('n', 'prize_type');
            $stock['merch'] = (int) ($byType['merch'] ?? 0);
            $stock['limited'] = (int) ($byType['limited'] ?? 0);
            $stock['voucher'] = (int) $byType->sum() - $stock['merch'] - $stock['limited'];
            $plan = Board::with('slots:id,board_id,prize_type')->orderBy('id')->get()->map(fn (Board $b) => [
                'merch' => $b->slots->where('prize_type', 'merch')->count(),
                'limited' => $b->slots->where('prize_type', 'limited')->count(),
                'voucher' => $b->slots->whereNotIn('prize_type', ['merch', 'limited'])->count(),
            ])->all();
        }
        $outlets = Outlet::whereNull('archived_at')->orderBy('code')->get();
        $slotCount = Slot::count();
        $uniqueCodes = Slot::distinct()->count('code');

        return Inertia::render('admin/generator', [
            'locked' => $locked,
            'runAt' => Setting::get('generator_run_at'),
            'stock' => $stock,
            'groups' => $this->groups($plan, $locked ? Board::with('outlet')->orderBy('id')->get()->map(fn (Board $b) => $b->outlet?->code ?? $b->code)->all() : $outlets->pluck('code')->all()),
            'checks' => [
                'totalMatches' => $stock['slots'] === $stock['voucher'] + $stock['merch'] + $stock['limited'],
                'boards' => $stock['boards'],
                'outletsActive' => $outlets->where('status', 'active')->count(),
                'outlets' => $outlets->count(),
                'qrTested' => $outlets->whereNotNull('qr_tested_at')->count(),
            ],
            'preview' => $locked ? [] : $this->preview($plan, $outlets->first()?->code ?? 'W01'),
            'result' => ['slots' => $slotCount, 'unique' => $uniqueCodes, 'duplicates' => $slotCount - $uniqueCodes],
            'emptyBoards' => Board::whereDoesntHave('slots')->whereHas('outlet', fn ($q) => $q->whereNull('archived_at'))->with('outlet')->get()->map(fn (Board $b) => $b->outlet?->code)->filter()->values(),
            'sampleCodes' => Slot::inRandomOrder()->limit(3)->pluck('code'),
            'pendingTypes' => $locked ? $this->pendingTypes() : [],
            'freeSlots' => $locked ? $this->prizes->freeSlots()->count() : 0,
            // Untuk "Pindahkan kotak antarjenis": jumlah kotak di papan dan yang masih bisa dipindah per jenis.
            'moveTypes' => $locked ? $this->moveTypes() : [],
        ]);
    }

    /** Jalankan sekali: isi semua papan kosong, lalu kunci. */
    public function run(Request $request): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Centang dulu bahwa stok dan warung sudah diperiksa.']);
        if ($this->locked()) {
            return back()->withErrors(['confirm' => 'Generator sudah dijalankan dan terkunci.']);
        }

        $created = DB::transaction(function () use ($request) {
            $created = $this->prizes->fillEmptyBoards();
            Setting::put('generator_run_at', Waktu::wib(now()));
            ActivityLogger::log('generator.run', 'settings', null, ['slots' => $created], $request->user());

            return $created;
        });

        return back()->with('status', "Generator selesai: {$created} kotak dan kode unik dibuat. Generator terkunci.");
    }

    /** Setelah terkunci: isi papan warung baru dari sisa stok. */
    public function fill(Request $request): RedirectResponse
    {
        if (! $this->locked()) {
            return back()->withErrors(['confirm' => 'Jalankan generator dulu.']);
        }
        $created = $this->prizes->fillEmptyBoards();
        ActivityLogger::log('generator.fill', 'settings', null, ['slots' => $created], $request->user());

        return back()->with('status', $created ? "{$created} kotak diisi untuk board baru." : 'Tidak ada papan kosong.');
    }

    /** Setelah terkunci: bagikan jenis voucher yang baru ditambah/diubah ke kotak papan yang belum dipakai. */
    public function distribute(Request $request): RedirectResponse
    {
        if (! $this->locked()) {
            return back()->withErrors(['confirm' => 'Jalankan generator dulu; semua jenis voucher ikut saat generator jalan.']);
        }
        $result = $this->prizes->rebalance();
        ActivityLogger::log('generator.distribute', 'settings', null, $result, $request->user());
        if ($result['slots'] === 0) {
            return back()->withErrors(['confirm' => 'Tidak ada kotak yang bisa dibagikan: semua kotak sudah dipasang/diklaim, atau tiap jenis tinggal satu di board-nya.']);
        }

        // Isi kotak berubah: voucher yang dicetak untuk papan ini harus dicetak ulang sebelum dipasang.
        $reduced = collect($result['reduced'])->map(fn ($n, $name) => "{$name} −{$n}")->implode(', ');

        return back()->with('status', "{$result['slots']} kotak berganti jenis voucher."
            .($reduced ? " Jumlah jenis lain dikurangi: {$reduced}." : '')
            .' Export dan cetak ulang kode untuk board: '.implode(', ', $result['outlets']).'.');
    }

    /** Isi kotak di luar jenis voucher yang bisa diganti dan dijadikan tujuan. */
    private const MOVE_KINDS = ['merch' => 'Merchandise', 'limited' => 'Limited edition'];

    /** Ganti isi kotak (jenis voucher, merchandise, atau limited edition) ke isi lain; kode kotak tidak berubah. */
    public function move(Request $request): RedirectResponse
    {
        if (! $this->locked()) {
            return back()->withErrors(['move' => 'Jalankan generator dulu; sebelum itu cukup ubah jumlah di Master data.']);
        }
        $kind = function ($attribute, $value, $fail) {
            if (! isset(self::MOVE_KINDS[$value]) && ! VoucherType::whereKey((int) $value)->exists()) {
                $fail('Pilih isi kotak dari daftar.');
            }
        };
        $data = $request->validate([
            'from' => ['required', $kind],
            'to' => ['required', 'different:from', $kind],
            'count' => ['nullable', 'integer', 'min:1'],
        ], ['to.different' => 'Pilih tujuan yang berbeda.', 'to.required' => 'Pilih tujuannya.', 'from.required' => 'Pilih isi yang diganti.']);
        $resolve = fn ($v) => isset(self::MOVE_KINDS[$v]) ? $v : VoucherType::findOrFail((int) $v);
        $name = fn ($k) => $k instanceof VoucherType ? $k->name : self::MOVE_KINDS[$k];
        $count = fn ($k) => $k instanceof VoucherType ? $k->fresh()->quantity : Slot::where('prize_type', $k)->count();
        [$from, $to] = [$resolve($data['from']), $resolve($data['to'])];

        $result = $this->prizes->moveSlots($from, $to, $data['count'] ?? null);
        ActivityLogger::log('generator.move', 'settings', null, ['from' => $name($from), 'to' => $name($to), ...$result], $request->user());
        if ($result['moved'] === 0) {
            return back()->withErrors(['move' => "Tidak ada kotak {$name($from)} yang bisa diganti (semua sudah dipakai, dipilih klaim, atau terpasang)."]);
        }
        $skipped = $result['skipped'] ? " {$result['skipped']} kotak tidak diganti (sudah dipakai, dipilih klaim, terpasang, atau di luar jumlah)." : '';

        return back()->with('status', "{$result['moved']} kotak {$name($from)} dipindah ke {$name($to)}. Jumlah sekarang: {$name($from)} {$count($from)}, {$name($to)} {$count($to)}.{$skipped} Board yang berubah: ".implode(', ', $result['outlets']).'.');
    }

    /** Pilihan isi kotak untuk kartu Ganti isi: merchandise, limited edition, lalu tiap jenis voucher. */
    private function moveTypes(): array
    {
        $onBoard = $this->prizes->onBoard();
        $movable = $this->prizes->untouchedSlots()->whereNotNull('voucher_type_id')->selectRaw('voucher_type_id, count(*) as n')->groupBy('voucher_type_id')->pluck('n', 'voucher_type_id');
        $kinds = collect(self::MOVE_KINDS)->map(function ($label, $key) {
            $n = Slot::where('prize_type', $key)->count();

            return ['id' => $key, 'name' => $label, 'quantity' => $n, 'on_board' => $n, 'movable' => $this->prizes->untouchedSlots()->where('prize_type', $key)->count()];
        })->values();

        return $kinds->concat(VoucherType::with('partner')->orderBy('name')->get()->map(fn (VoucherType $t) => [
            'id' => $t->id,
            'name' => $t->name.($t->partner?->name ? " · {$t->partner->name}" : ($t->partner_label ? " · {$t->partner_label}" : '')),
            'quantity' => $t->quantity,
            'on_board' => (int) ($onBoard[$t->id] ?? 0),
            'movable' => (int) ($movable[$t->id] ?? 0),
        ]))->all();
    }

    /** Jenis voucher yang kotaknya di papan masih kurang dari jumlah di master data. */
    private function pendingTypes(): array
    {
        $onBoard = $this->prizes->onBoard();

        return VoucherType::orderBy('id')->get()
            ->map(fn (VoucherType $t) => ['id' => $t->id, 'name' => $t->name, 'quantity' => $t->quantity, 'on_board' => $onBoard[$t->id] ?? 0])
            ->filter(fn ($t) => $t['on_board'] < $t['quantity'])->values()->all();
    }

    /** Terkunci bila pernah dijalankan, atau bila papan sudah berisi sebelum ada generator (data lama). */
    private function locked(): bool
    {
        return (bool) Setting::get('generator_run_at') || Slot::exists();
    }

    /**
     * Ringkasan pembagian: papan dengan isi yang sama dikelompokkan, mis. "W01–W19 · 19 papan".
     *
     * @param  list<array{merch: int, limited: int, voucher: int}>  $plan
     * @param  list<string>  $codes
     */
    private function groups(array $plan, array $codes): array
    {
        $groups = [];
        foreach ($plan as $i => $counts) {
            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['counts'] === $counts) {
                $groups[$last]['to'] = $codes[$i] ?? $groups[$last]['to'];
                $groups[$last]['boards']++;
            } else {
                $groups[] = ['from' => $codes[$i] ?? 'W'.($i + 1), 'to' => $codes[$i] ?? 'W'.($i + 1), 'boards' => 1, 'counts' => $counts];
            }
        }

        return $groups;
    }

    /** Pratinjau 7 slot pertama papan pertama (belum disimpan; Acak ulang membuat ulang). */
    private function preview(array $plan, string $code): array
    {
        $first = $plan[0] ?? ['merch' => 0, 'limited' => 0, 'voucher' => 25];
        $kinds = array_merge(array_fill(0, $first['merch'], 'Merchandise'), array_fill(0, $first['limited'], 'Limited edition'), array_fill(0, $first['voucher'], 'Voucher'));
        shuffle($kinds);
        $rows = [];
        foreach (array_slice($kinds, 0, 7) as $n => $kind) {
            $rows[] = [
                'board' => $code,
                'position' => chr(65 + intdiv($n, 5)).($n % 5 + 1),
                'kind' => $kind,
                'code' => collect(range(1, 6))->map(fn () => self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)])->implode(''),
            ];
        }

        return $rows;
    }
}
