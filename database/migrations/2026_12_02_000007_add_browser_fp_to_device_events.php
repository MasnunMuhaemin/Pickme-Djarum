<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sidik jari browser (hash ciri perangkat dari browser). Tetap sama walau cookie/penyimpanan dihapus atau mode
 * penyamaran, jadi dipakai untuk mengenali satu HP yang membuat beberapa akun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->string('browser_fp', 64)->nullable()->after('device_id');
            $table->index('browser_fp');
        });
    }

    public function down(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->dropIndex(['browser_fp']);
            $table->dropColumn('browser_fp');
        });
    }
};
