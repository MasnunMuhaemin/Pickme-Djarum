<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\PackCode;
use App\Services\PackCodeService;
use Illuminate\Database\Seeder;

/**
 * Data dummy QR bungkus rokok: tiap warung aktif mendapat 60 kode (21 warung ≈ 1.260 bungkus). Kode hanya berlaku di
 * warungnya dan sekali pakai. Aman dijalankan ulang: warung yang sudah punya kode tidak ditambah.
 */
class DemoPackCodeSeeder extends Seeder
{
    public const PER_OUTLET = 60;

    public function run(PackCodeService $packs): void
    {
        foreach (Outlet::whereNull('archived_at')->orderBy('code')->get() as $outlet) {
            if (! PackCode::where('outlet_id', $outlet->id)->exists()) {
                $packs->generate($outlet, self::PER_OUTLET, 'dummy-'.$outlet->code);
            }
        }
    }
}
