<?php

use App\Models\Partner;
use App\Models\Voucher;
use Illuminate\Database\Migrations\Migration;

/**
 * Voucher warung/galon lama punya partner_id kosong. Isi dari akun mitra bertipe outlet milik warung tempat klaim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Voucher::whereNull('partner_id')->where('type', 'voucher')->with('claim')->chunkById(500, function ($vouchers) {
            foreach ($vouchers as $voucher) {
                $partnerId = Partner::where('outlet_id', $voucher->claim?->outlet_id)->where('type', 'outlet')->value('id');
                if ($partnerId) {
                    $voucher->update(['partner_id' => $partnerId]);
                }
            }
        });
    }

    public function down(): void
    {
        // Data lama tidak dibedakan dari data baru; pengembalian otomatis bisa menghapus partner yang benar.
    }
};
