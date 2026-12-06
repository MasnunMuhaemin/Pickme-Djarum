<?php

namespace App\Http\Middleware;

use App\Support\AdminAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Panel admin hanya untuk akun users bertanda admin. Diperiksa di backend; menyembunyikan menu di frontend
 * bukan kontrol keamanan (PRD bagian B §9).
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()) {
            return redirect()->guest(route('login'));
        }

        abort_unless($request->user()->is_admin, 403, 'Halaman ini khusus admin.');
        // Viewer hanya membaca; semua aksi yang mengubah data butuh peran operator atau super admin.
        abort_unless($request->isMethodSafe() || $request->user()->canManage(), 403, 'Akun Anda hanya bisa melihat data.');
        // Izin per akun dari super admin (Peserta > tab Admin > Akses menu): Buka dan Ubah per menu.
        abort_unless(AdminAccess::allows($request), 403, $request->isMethodSafe() ? 'Akun Anda tidak punya akses ke halaman ini.' : 'Akun Anda hanya bisa melihat menu ini.');

        return $next($request);
    }
}
