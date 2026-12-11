<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\Slot;
use App\Support\ExportGuard;
use App\Support\Waktu;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CMS Peta (desain): tab "Titik dan mitra" (sebaran warung dan mitra) dan "Sebaran peserta". Lokasi peserta hanya
 * dari pilihan Area kos di form daftar: tiap area tampil sebagai lingkaran (titik tengah dan radius diisi admin)
 * dengan jumlah pesertanya, tanpa titik per peserta.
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
            // Jumlah peserta per area kos (angka agregat saja, tanpa nama dan nomor).
            'areas' => Area::withCount(['outlets', 'participants'])->orderBy('name')->get()->map(fn (Area $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'outlets' => $a->outlets_count,
                'participants' => $a->participants_count,
                'lat' => $a->lat !== null ? (float) $a->lat : null,
                'lng' => $a->lng !== null ? (float) $a->lng : null,
                'radius' => $a->radius_m,
            ]),
            'campus' => config('participant.campus'),
            // Peserta tanpa area (data lama), supaya total di CMS tetap cocok.
            'withoutArea' => Participant::whereNull('area_id')->count(),
            // Peserta unik dengan klaim berhasil di tiap warung.
            'participantsByOutlet' => $this->participantsByOutlet(),
        ]);
    }

    /** Ekspor CSV agregat: jumlah peserta per area kos, lalu per warung. Tanpa data per peserta. */
    public function export(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'peta');
        $areas = Area::withCount('participants')->orderBy('name')->get();
        $outlets = Outlet::orderBy('code')->get(['id', 'code', 'name']);

        return response()->streamDownload(function () use ($areas, $outlets) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Kelompok', 'Nama', 'Jumlah peserta']);
            foreach ($areas as $a) {
                fputcsv($out, ['Area kos', $a->name, $a->participants_count]);
            }
            fputcsv($out, ['Area kos', 'Tanpa area', Participant::whereNull('area_id')->count()]);
            $byOutlet = $this->participantsByOutlet();
            foreach ($outlets as $o) {
                fputcsv($out, ['Warung (klaim berhasil)', "{$o->code} · {$o->name}", $byOutlet[$o->id] ?? 0]);
            }
            fclose($out);
        }, 'sebaran-peserta-'.Waktu::wib(now(), 'Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<int, int> outlet_id => jumlah peserta unik dengan klaim berhasil. */
    private function participantsByOutlet(): array
    {
        return Claim::query()->where('status', 'approved')
            ->selectRaw('outlet_id, count(distinct participant_id) as n')
            ->groupBy('outlet_id')->pluck('n', 'outlet_id')->map(fn ($n) => (int) $n)->all();
    }
}
