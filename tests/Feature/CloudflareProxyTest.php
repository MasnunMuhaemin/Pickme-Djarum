<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** IP peserta di balik Cloudflare (bootstrap/app.php trustProxies). */
class CloudflareProxyTest extends TestCase
{
    public function test_client_ip_is_read_only_through_cloudflare(): void
    {
        Route::get('/_ip', fn () => request()->ip())->middleware('web');
        $forwarded = ['HTTP_X_FORWARDED_FOR' => '36.85.10.20'];

        // Lewat Cloudflare: IP asli dari header.
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.1.1'] + $forwarded)->get('/_ip')->assertSee('36.85.10.20');
        // Bukan dari Cloudflare: header palsu diabaikan.
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'] + $forwarded)->get('/_ip')->assertSee('8.8.8.8');
    }
}
