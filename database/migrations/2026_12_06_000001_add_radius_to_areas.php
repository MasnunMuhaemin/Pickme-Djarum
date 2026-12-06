<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Radius lingkaran area kos di CMS Peta (diisi admin). Hanya menambah kolom; data lama tidak berubah. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->unsignedInteger('radius_m')->nullable()->after('lng');
        });
    }

    public function down(): void
    {
        Schema::table('areas', function (Blueprint $table) {
            $table->dropColumn('radius_m');
        });
    }
};
