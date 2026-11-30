<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu akun peserta per perangkat: sidik jari cookie HttpOnly dibuat middleware dan disimpan saat daftar/masuk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->string('fingerprint', 64)->nullable()->unique()->after('whatsapp');
        });
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $table) {
            $table->dropColumn('fingerprint');
        });
    }
};
