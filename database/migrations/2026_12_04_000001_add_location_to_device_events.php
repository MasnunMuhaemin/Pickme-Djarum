<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lokasi HP saat peserta masuk (bila diizinkan), untuk sebaran peserta di CMS Peta. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->decimal('lat', 9, 6)->nullable()->after('ip');
            $table->decimal('lng', 9, 6)->nullable()->after('lat');
            $table->unsignedInteger('accuracy_m')->nullable()->after('lng');
        });
    }

    public function down(): void
    {
        Schema::table('device_events', function (Blueprint $table) {
            $table->dropColumn(['lat', 'lng', 'accuracy_m']);
        });
    }
};
