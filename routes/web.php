<?php

use App\Http\Controllers\Participant\OutletQrController;
use App\Support\Domains;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 * Tiga peran: peserta, mitra, admin. Mode subdomain (config/domains.php) memisahkan per domain tanpa awalan alamat;
 * tanpa itu (lokal dan test) satu domain dengan awalan /participant, /mitra, /admin.
 */

// Admin (CMS): login, pengaturan akun, dan panel admin.
Route::group(Domains::group('admin'), function () {
    Route::middleware(['auth'])->group(function () {
        // Akun admin langsung ke panel admin setelah masuk.
        Route::get('dashboard', function () {
            return request()->user()->is_admin ? to_route('admin.beranda') : Inertia::render('dashboard');
        })->name('dashboard');
    });

    require __DIR__.'/settings.php';
    require __DIR__.'/auth.php';
    require __DIR__.'/admin.php';
});

// Portal mitra.
Route::group(Domains::group('partner'), function () {
    require __DIR__.'/partner.php';
});

// Peserta, termasuk alamat QR papan warung.
Route::group(Domains::group('participant'), function () {
    if (! Domains::enabled()) {
        Route::redirect('/', '/participant')->name('home');
    } else {
        // Alamat lama di domain utama (/admin/..., /mitra/...) dialihkan ke subdomainnya.
        foreach (['admin' => 'admin', 'mitra' => 'partner'] as $old => $role) {
            Route::get($old.'/{path?}', fn (Request $request, ?string $path = null) => redirect()->away(
                $request->getScheme().'://'.Domains::host($role).'/'.$path.($request->getQueryString() ? '?'.$request->getQueryString() : ''),
                301,
            ))->where('path', '.*');
        }
        Route::get('participant/{path?}', fn (Request $request, ?string $path = null) => redirect(
            '/'.$path.($request->getQueryString() ? '?'.$request->getQueryString() : ''),
            301,
        ))->where('path', '.*');
    }

    // QR per titik: satu alamat tetap yang tidak berubah setelah dicetak, mis. /w07 (PRD FR-06).
    Route::get('{outlet}', OutletQrController::class)->where('outlet', '[A-Za-z][0-9]{2}')->name('qr.outlet');

    require __DIR__.'/participant.php';
});
