<?php

namespace App\Http\Middleware;

use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\Setting;
use App\Support\AdminAccess;
use App\Support\AdminQueues;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
                'participant' => $request->session()->get('participant_id')
                    ? Participant::find($request->session()->get('participant_id'))
                    : null,
            ],
            // Panel admin: badge antrean di sidebar dan status jeda untuk Tombol Darurat.
            'admin' => fn () => $request->user()?->is_admin && $request->routeIs('admin.*') ? [
                'badges' => AdminQueues::badges(),
                // Viewer: tombol aksi disembunyikan (server tetap menolak lewat EnsureAdmin).
                'canManage' => $request->user()->canManage(),
                // Izin menu akun ini: sidebar, tombol aksi, dan tombol export mengikuti (server tetap menolak).
                'access' => AdminAccess::of($request->user()),
                'editableMenus' => array_keys(array_filter(AdminAccess::MENUS, fn ($menu) => $menu[2] !== null)),
                'paused' => Setting::programPaused(),
                'pauseReason' => Setting::get('program_pause_reason'),
                'outlets' => Outlet::whereNull('archived_at')->orderBy('code')->get(['id', 'code', 'name', 'status']),
            ] : null,
            // Akun mitra yang sedang masuk (halaman /mitra): nama di header.
            'partner' => fn () => $request->routeIs('mitra.*') && $request->session()->get('partner_id')
                ? Partner::find($request->session()->get('partner_id'))?->only(['name', 'type'])
                : null,
            // Mystery gift aktif/nonaktif (CMS): kado di kartu cap disembunyikan saat nonaktif.
            'mysteryEnabled' => fn () => $request->routeIs('participant.*') ? (bool) Setting::get('mystery_enabled', true) : null,
            // Batas usia pendaftar dari Pengaturan CMS (participant.min_age), untuk teks form daftar dan persetujuan.
            'minAge' => fn () => $request->routeIs('participant.*') ? (int) config('participant.min_age') : null,
            // Kalimat di gambar voucher peserta (diatur admin di Pengaturan).
            'voucherLines' => fn () => $request->routeIs('participant.*') ? Setting::voucherLines() : null,
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'pin' => fn () => $request->session()->get('partner_pin'),
                // Tautan WhatsApp berisi kode mystery gift setelah admin menyimpan kode.
                'mysteryWa' => fn () => $request->session()->get('mystery_wa'),
            ],
        ]);
    }
}
