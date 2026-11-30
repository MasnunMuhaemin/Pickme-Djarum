<?php

namespace Database\Seeders;

use App\Models\Area;
use App\Models\Outlet;
use App\Services\SlotPrizeService;
use Illuminate\Database\Seeder;

/**
 * Data contoh Peta (desain CMS): 5 area kos dan 20 warung titik W01–W20 dengan koordinat di sekitar kampus.
 * Kode yang sudah ada tidak diubah, jadi aman dijalankan ulang dan tidak menimpa isian admin.
 */
class DemoOutletMapSeeder extends Seeder
{
    /** Area kos: titik tengah perkiraan relatif terhadap kampus (Telkom University). */
    private const AREAS = [
        'Sukabirus' => [-6.9755, 107.6262],
        'Sukapura' => [-6.9690, 107.6330],
        'PGA' => [-6.9775, 107.6365],
        'WDP' => [-6.9805, 107.6300],
        'PBB' => [-6.9700, 107.6390],
    ];

    /** [kode, nama, area]. Pembagian mengikuti desain: Sukabirus 7, Sukapura 7, PGA 3, WDP 2, PBB 1. */
    private const OUTLETS = [
        ['W01', 'Warung Bu Imas', 'Sukabirus'], ['W02', 'Warung Mang Ujang', 'Sukabirus'], ['W03', 'Warung Teh Rina', 'Sukabirus'],
        ['W04', 'Warung Pak Dadang', 'Sukabirus'], ['W05', 'Warung Bi Euis', 'Sukabirus'], ['W06', 'Warung Kang Asep', 'Sukabirus'],
        ['W07', 'Warung Djarum', 'Sukabirus'], ['W08', 'Warung Sukapura', 'Sukapura'], ['W09', 'Warung Ceu Popon', 'Sukapura'],
        ['W10', 'Warung Mas Joko', 'Sukapura'], ['W11', 'Warung Bu Neneng', 'Sukapura'], ['W12', 'Warung Pak Endang', 'Sukapura'],
        ['W13', 'Warung Teh Lilis', 'Sukapura'], ['W14', 'Warung Kang Ade', 'Sukapura'], ['W15', 'Warung Bu Yati', 'PGA'],
        ['W16', 'Warung Mang Oding', 'PGA'], ['W17', 'Warung Teh Siti', 'PGA'], ['W18', 'Warung Pak Ujang', 'WDP'],
        ['W19', 'Warung Bi Ocoh', 'WDP'], ['W20', 'Warung Kang Dedi', 'PBB'],
    ];

    public function run(SlotPrizeService $prizes): void
    {
        $areas = collect(self::AREAS)->mapWithKeys(function ($center, $name) {
            $area = Area::firstOrCreate(['name' => $name], ['is_delivery_area' => true]);
            // Titik tengah area untuk pin area kos; isian admin tidak ditimpa.
            if ($area->lat === null) {
                $area->update(['lat' => $center[0], 'lng' => $center[1]]);
            }

            return [$name => $area];
        });

        $byArea = [];
        foreach (self::OUTLETS as [$code, $name, $areaName]) {
            $i = $byArea[$areaName] = ($byArea[$areaName] ?? -1) + 1;
            [$lat, $lng] = self::AREAS[$areaName];
            // Sebar warung dalam area: lingkaran kecil (±150–350 m) dengan sudut emas supaya tidak menumpuk.
            $point = ['lat' => round($lat + cos($i * 2.4) * 0.0018 * (1 + $i % 2), 7), 'lng' => round($lng + sin($i * 2.4) * 0.0018 * (1 + $i % 2), 7)];

            $outlet = Outlet::where('code', $code)->first();
            if (! $outlet) {
                $outlet = $prizes->createOutlet($code, $name, [$areas[$areaName]->id]);
                $outlet->update(['whatsapp' => '0812'.str_pad((string) (55500000 + (int) substr($code, 1)), 8, '0', STR_PAD_LEFT), ...$point]);
            } elseif ($outlet->lat === null) {
                $outlet->update($point);
            }
        }

        // Papan warung baru diisi dari sisa stok (setara "Isi papan baru" di Generator kode).
        $prizes->fillEmptyBoards();
    }
}
