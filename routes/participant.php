<?php

use App\Http\Controllers\Participant\CardController;
use App\Http\Controllers\Participant\ClaimController;
use App\Http\Controllers\Participant\ConsentController;
use App\Http\Controllers\Participant\GiftController;
use App\Http\Controllers\Participant\HomeController;
use App\Http\Controllers\Participant\MapController;
use App\Http\Controllers\Participant\ParticipantAuthController;
use App\Http\Controllers\Participant\RewardController;
use App\Http\Controllers\Participant\ScanController;
use App\Http\Controllers\Participant\SupportController;
use App\Http\Controllers\Participant\VoucherController;
use App\Support\Domains;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::prefix(Domains::prefix('participant'))->middleware('fingerprint')->name('participant.')->group(function () {
    Route::get('/', [HomeController::class, 'show'])->name('home');

    Route::get('scan', [ScanController::class, 'show'])->name('scan');
    Route::post('scan', [ScanController::class, 'resolve'])->name('scan.resolve');
    Route::get('lupa-pin', [SupportController::class, 'showForgotPin'])->name('lupa-pin');
    Route::post('lupa-pin', [SupportController::class, 'storeForgotPin'])->name('lupa-pin.store');

    Route::get('daftar', [ParticipantAuthController::class, 'showRegister'])->name('daftar');
    Route::post('daftar', [ParticipantAuthController::class, 'register'])->name('daftar.store');
    Route::get('masuk', [ParticipantAuthController::class, 'showLogin'])->name('masuk');
    Route::post('masuk', [ParticipantAuthController::class, 'login'])->name('masuk.store');
    Route::post('keluar', [ParticipantAuthController::class, 'logout'])->name('keluar');
    // Dulu halaman "Belum bisa ikut"; sekarang popup di form daftar. Tautan lama ke beranda.
    Route::redirect('daftar/belum-bisa', '/participant')->name('daftar.belum-bisa');

    // Halaman persetujuan bisa dibaca tamu dari form daftar; menyimpan persetujuan tetap wajib masuk.
    Route::get('persetujuan', [ConsentController::class, 'show'])->name('persetujuan');

    Route::middleware('participant')->group(function () {
        Route::post('persetujuan', [ConsentController::class, 'store'])->name('persetujuan.store');

        // Langkah klaim (P4 sampai P6): wajib sudah menyetujui teks versi terbaru, wajib mahasiswa, dan
        // tidak bisa dibuka saat program atau titik dijeda (PRD bagian 10).
        Route::middleware(['consented', 'student', 'claim-open'])->group(function () {
            Route::get('foto', [ClaimController::class, 'showPhoto'])->name('foto');
            Route::post('foto', [ClaimController::class, 'storePhoto'])->name('foto.store');
            // Cek cepat QR bungkus rokok sebelum foto dikirim; dibatasi supaya kode tidak bisa ditebak beruntun.
            Route::post('qr-bungkus', [ClaimController::class, 'checkPack'])->middleware('throttle:30,1')->name('qr-bungkus');
            Route::get('slot', [ClaimController::class, 'showSlot'])->name('slot');
            Route::post('slot', [ClaimController::class, 'submitCode'])->name('slot.store');
        });

        Route::get('klaim/berhasil', [ClaimController::class, 'showSuccess'])->name('klaim.berhasil');
        Route::get('klaim/{code}/ditolak', [ClaimController::class, 'showRejected'])->name('klaim.ditolak');
    });

    // Layar papan lama sudah dihapus; tautan lama diarahkan ke beranda.
    Route::redirect('papan', '/participant');

    Route::middleware('participant')->group(function () {
        Route::get('hadiah', [RewardController::class, 'index'])->name('hadiah');
        Route::get('mystery-gift', [RewardController::class, 'mystery'])->name('mystery-gift');
        Route::get('profil', [HomeController::class, 'profile'])->name('profil');
        Route::get('voucher/{code?}', [VoucherController::class, 'show'])->name('voucher');
        Route::get('nomor-tujuan/{voucherId?}', [GiftController::class, 'showDestination'])->name('nomor-tujuan');
        Route::post('nomor-tujuan/{voucherId?}', [GiftController::class, 'storeDestination'])->name('nomor-tujuan.store');
        Route::get('hadiah-barang/{giftId}', [GiftController::class, 'show'])->whereNumber('giftId')->name('hadiah-barang');
    });
    Route::get('terima-kasih', fn () => Inertia::render('participant/terima-kasih'))->name('terima-kasih');

    Route::get('kartu', [CardController::class, 'index'])->name('kartu');
    // Peta papan warung dan mitra voucher; terbuka juga untuk tamu.
    Route::get('peta', MapController::class)->name('peta');

    Route::get('mahasiswa', [SupportController::class, 'showStudent'])->name('mahasiswa');
    Route::post('mahasiswa', [SupportController::class, 'storeStudent'])->name('mahasiswa.store');
    Route::get('mahasiswa/khusus', [SupportController::class, 'showStudentBlocked'])->name('mahasiswa.khusus');
});
