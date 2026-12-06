<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QR di bungkus rokok: satu kode = satu bungkus = satu klaim, khusus satu warung. `pack_scans` mencatat setiap percobaan
 * (termasuk yang gagal) untuk dashboard dan deteksi kecurangan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pack_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 20)->unique();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('batch', 40);
            $table->string('status', 10)->default('unused'); // unused, used, void
            $table->foreignId('claim_id')->nullable()->constrained('claims')->nullOnDelete();
            $table->foreignId('participant_id')->nullable()->constrained('participants')->nullOnDelete();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['outlet_id', 'status']);
        });

        Schema::create('pack_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('participant_id')->nullable()->constrained('participants')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->string('code', 120)->nullable();
            $table->string('result', 20); // unreadable, outlet_qr, unknown, wrong_outlet, used, ok
            $table->foreignId('claim_id')->nullable()->constrained('claims')->nullOnDelete();
            $table->string('device_id')->nullable();
            $table->timestamps();
            $table->index(['code', 'participant_id']);
            $table->index(['result', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pack_scans');
        Schema::dropIfExists('pack_codes');
    }
};
