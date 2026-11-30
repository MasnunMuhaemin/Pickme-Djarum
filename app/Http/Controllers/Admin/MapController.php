<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\Slot;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CMS Peta (desain): tab "Titik dan mitra" (sebaran warung dan mitra) dan "Sebaran peserta" (pita waktu tempuh
 * kos ke kampus dari form daftar). Sebaran peserta hanya angka per pita, tanpa titik per peserta.
 */
class MapController extends Controller
{
    public function index(): Response
    {
        $counts = Slot::query()->selectRaw("board_id, count(*) as total, sum(case when status = 'used' then 1 else 0 end) as used")
            ->groupBy('board_id')->get()->keyBy('board_id');

        $outlets = Outlet::with(['area', 'board'])->orderBy('code')->get()->map(fn (Outlet $o) => [
            'id' => $o->id,
            'code' => $o->code,
            'label' => substr($o->code, 1),
            'name' => $o->name,
            'area_id' => $o->area_id,
            'area_ids' => array_values(array_unique(array_filter([$o->area_id, ...$o->areas()->pluck('areas.id')->all()]))),
            'area' => $o->area?->name,
            'active' => $o->status === 'active',
            'used' => (int) ($counts[$o->board?->id]->used ?? 0),
            'total' => (int) ($counts[$o->board?->id]->total ?? 0),
            'lat' => $o->lat !== null ? (float) $o->lat : null,
            'lng' => $o->lng !== null ? (float) $o->lng : null,
        ]);

        $partners = Partner::where('type', 'umum')->where('status', 'active')->orderBy('name')->get()->map(fn (Partner $p) => [
            'id' => $p->id,
            'name' => $p->name,
            'lat' => $p->lat !== null ? (float) $p->lat : null,
            'lng' => $p->lng !== null ? (float) $p->lng : null,
            'maps' => $p->maps_url,
        ]);

        return Inertia::render('admin/peta', [
            'outlets' => $outlets,
            'partners' => $partners,
            'areas' => Area::withCount('outlets')->orderBy('name')->get()->map(fn (Area $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'outlets' => $a->outlets_count,
                'lat' => $a->lat !== null ? (float) $a->lat : null,
                'lng' => $a->lng !== null ? (float) $a->lng : null,
            ]),
            'campus' => config('participant.campus'),
            'bands' => collect(config('participant.travel_bands'))->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            // Jumlah peserta per area dan pita (angka agregat saja).
            'bandsByArea' => $this->bandsByArea(),
            // Peserta yang pernah klaim berhasil di tiap warung, per pita.
            'bandsByOutlet' => $this->bandsByOutlet(),
        ]);
    }

    /** Ekspor CSV agregat: jumlah peserta per area dan pita, lalu per warung dan pita. Tanpa data per peserta. */
    public function export(): StreamedResponse
    {
        $bands = config('participant.travel_bands');
        $areas = Area::pluck('name', 'id');
        $outlets = Outlet::orderBy('code')->get(['id', 'code', 'name']);

        return response()->streamDownload(function () use ($bands, $areas, $outlets) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Kelompok', 'Nama', ...array_values($bands), 'Belum diisi', 'Total']);
            foreach ($this->bandsByArea() as $areaId => $row) {
                fputcsv($out, ['Area', $areas[$areaId] ?? 'Tanpa area', ...$this->row($row, $bands)]);
            }
            $byOutlet = $this->bandsByOutlet();
            foreach ($outlets as $o) {
                fputcsv($out, ['Warung', "{$o->code} · {$o->name}", ...$this->row($byOutlet[$o->id] ?? [], $bands)]);
            }
            fclose($out);
        }, 'sebaran-peserta-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<int|string, array<string, int>> area_id => [pita => jumlah]; pita kosong disimpan sebagai "none". */
    private function bandsByArea(): array
    {
        return Participant::query()->selectRaw('area_id, travel_band, count(*) as n')->groupBy('area_id', 'travel_band')->get()
            ->groupBy(fn ($r) => (string) ($r->area_id ?? 0))
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->travel_band ?? 'none' => (int) $r->n])->all())
            ->all();
    }

    /** @return array<int, array<string, int>> outlet_id => [pita => jumlah peserta unik dengan klaim berhasil]. */
    private function bandsByOutlet(): array
    {
        return Claim::query()->where('claims.status', 'approved')
            ->join('participants', 'participants.id', '=', 'claims.participant_id')
            ->selectRaw('claims.outlet_id, participants.travel_band, count(distinct claims.participant_id) as n')
            ->groupBy('claims.outlet_id', 'participants.travel_band')->get()
            ->groupBy('outlet_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($r) => [$r->travel_band ?? 'none' => (int) $r->n])->all())
            ->all();
    }

    /** @param  array<string, int>  $counts */
    private function row(array $counts, array $bands): array
    {
        $cells = array_map(fn ($key) => $counts[$key] ?? 0, array_keys($bands));
        $none = $counts['none'] ?? 0;

        return [...$cells, $none, array_sum($cells) + $none];
    }
}
