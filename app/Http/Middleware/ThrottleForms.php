<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pembatas kiriman form (POST/PUT/PATCH/DELETE) di seluruh aplikasi, supaya form tidak bisa dibanjiri.
 * Batas dihitung per pengguna yang masuk (admin, peserta, mitra), atau per IP bila belum masuk.
 * shortcut: pembatas aplikasi ini bukan perlindungan DDoS jaringan; serangan besar ditahan di server/CDN (mis. Cloudflare).
 */
class ThrottleForms
{
    /** Form masuk/daftar/lupa PIN: per IP + alamat. Longgar karena satu wifi kampus bisa dipakai banyak peserta. */
    private const AUTH_ROUTES = [
        'login', 'login.store', 'password.email', 'password.store', 'register', 'register.store',
        'participant.masuk.store', 'participant.daftar.store', 'participant.lupa-pin.store', 'mitra.masuk.store',
    ];

    /** Unggah foto (berat di server). */
    private const UPLOAD_ROUTES = ['participant.foto.store', 'mitra.foto.store'];

    /** @var array<string, array{0: int, 1: string}> batas per menit dan pesan */
    public const LIMITS = [
        'auth' => [20, 'Terlalu banyak percobaan dari jaringan ini. Tunggu 1 menit lalu coba lagi.'],
        'upload' => [10, 'Terlalu banyak foto dikirim. Tunggu 1 menit lalu coba lagi.'],
        'form' => [60, 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.'],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe()) {
            return $next($request);
        }

        $route = $request->route()?->getName() ?? '';
        $bucket = in_array($route, self::AUTH_ROUTES, true) ? 'auth' : (in_array($route, self::UPLOAD_ROUTES, true) ? 'upload' : 'form');
        $who = match (true) {
            $bucket === 'auth' => 'ip:'.$request->ip(),
            (bool) $request->user() => 'admin:'.$request->user()->id,
            (bool) $request->session()->get('participant_id') => 'participant:'.$request->session()->get('participant_id'),
            (bool) $request->session()->get('partner_id') => 'partner:'.$request->session()->get('partner_id'),
            default => 'ip:'.$request->ip(),
        };
        [$max, $message] = self::LIMITS[$bucket];
        $key = "forms:{$bucket}:{$who}".($bucket === 'auth' ? ":{$route}" : '');

        if (RateLimiter::tooManyAttempts($key, $max)) {
            $seconds = RateLimiter::availableIn($key);
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $message], 429)->header('Retry-After', (string) $seconds);
            }

            // Inertia/form biasa: kembali ke halaman dengan pesan, bukan halaman error 429.
            return back(303)->withErrors(['throttle' => $message])->with('status', $message);
        }
        RateLimiter::hit($key, 60);

        return $next($request);
    }
}
