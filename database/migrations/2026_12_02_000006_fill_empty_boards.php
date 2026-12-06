<?php

use App\Services\SlotPrizeService;
use Illuminate\Database\Migrations\Migration;

/**
 * Warung yang ditambahkan sebelum generator terkunci bisa punya papan kosong (mis. W80).
 * Isi dari sisa stok supaya tidak ada papan 0/0 dengan status aktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(SlotPrizeService::class)->fillEmptyBoards();
    }

    public function down(): void
    {
        // Slot yang sudah terisi tidak dibedakan dari slot generator awal.
    }
};
