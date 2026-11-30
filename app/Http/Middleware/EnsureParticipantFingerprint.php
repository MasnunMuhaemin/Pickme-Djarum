<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sidik jari peserta: cookie HttpOnly berumur panjang, sama untuk HTTP dan HTTPS.
 * Dipakai bersama data server untuk menahan pendaftaran akun kedua dari perangkat yang sama.
 */
class EnsureParticipantFingerprint
{
    public const NAME = 'pcid';

    private const MINUTES = 525600;

    public function handle(Request $request, Closure $next): Response
    {
        $fresh = ! $request->hasCookie(self::NAME);
        if ($fresh) {
            $request->cookies->set(self::NAME, (string) Str::uuid());
        }

        $response = $next($request);
        if ($fresh) {
            $response->cookie(cookie()->make(self::NAME, (string) $request->cookie(self::NAME), self::MINUTES, '/', null, false, true, false, 'lax'));
        }

        return $response;
    }
}
