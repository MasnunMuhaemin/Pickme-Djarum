<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sebaran peserta (CMS Peta): pita waktu tempuh kos ke kampus dari form daftar, dan lokasi kos opsional
 * yang diambil dari GPS HP peserta atas izinnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->string('travel_band', 10)->nullable()->after('area_id');
            $table->decimal('kos_lat', 9, 6)->nullable()->after('travel_band');
            $table->decimal('kos_lng', 9, 6)->nullable()->after('kos_lat');
            $table->unsignedInteger('lokasi_akurasi_m')->nullable()->after('kos_lng');
            $table->timestamp('izin_lokasi_at')->nullable()->after('lokasi_akurasi_m');
        });
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn(['travel_band', 'kos_lat', 'kos_lng', 'lokasi_akurasi_m', 'izin_lokasi_at']);
        });
    }
};
