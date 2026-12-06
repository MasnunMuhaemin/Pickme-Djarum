<?php

use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureParticipantFingerprint;
use App\Http\Middleware\EnsureParticipant;
use App\Http\Middleware\EnsurePartner;
use App\Http\Middleware\EnsureClaimOpen;
use App\Http\Middleware\EnsureConsent;
use App\Http\Middleware\EnsureStudent;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\ThrottleForms;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Di balik Cloudflare: IP asli peserta dibaca dari X-Forwarded-For, tetapi hanya bila permintaan datang dari
        // jaringan Cloudflare (header dari sumber lain diabaikan). Dipakai batas percobaan dan catatan perangkat.
        // shortcut: daftar IP Cloudflare ditulis tetap; perbarui dari https://www.cloudflare.com/ips/ bila berubah.
        $middleware->trustProxies(
            at: [
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
                '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
                '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
                '2a06:98c0::/29', '2c0f:f248::/32',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );
        $middleware->web(append: [
            // Batas kiriman form untuk seluruh aplikasi (peserta, mitra, admin).
            ThrottleForms::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'participant' => EnsureParticipant::class,
            'fingerprint' => EnsureParticipantFingerprint::class,
            'partner' => EnsurePartner::class,
            'student' => EnsureStudent::class,
            'consented' => EnsureConsent::class,
            'claim-open' => EnsureClaimOpen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Halaman error bertema PICK(ME) (resources/js/pages/error.tsx). Saat APP_DEBUG=true tetap halaman debug Laravel.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            $status = $response->getStatusCode();
            if ($status === 419) {
                // Sesi/halaman kedaluwarsa (token CSRF): kembali dan minta coba lagi, bukan halaman error.
                return back()->with('status', 'Halaman sudah lama terbuka. Silakan coba lagi.');
            }
            if (! config('app.debug') && in_array($status, [403, 404, 500, 503], true) && ! $request->expectsJson()) {
                return Inertia::render('error', ['status' => $status])->toResponse($request)->setStatusCode($status);
            }

            return $response;
        });
    })->create();
