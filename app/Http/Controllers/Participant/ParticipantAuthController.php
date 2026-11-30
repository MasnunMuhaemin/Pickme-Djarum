<?php

namespace App\Http\Controllers\Participant;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureParticipantFingerprint;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Models\Area;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Reject;
use App\Services\DeviceService;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

class ParticipantAuthController extends Controller
{
    public function showRegister(Request $request): Response|RedirectResponse
    {
        return $this->authPage($request, 'register');
    }

    public function showLogin(Request $request): Response|RedirectResponse
    {
        return $this->authPage($request, 'login');
    }

    /**
     * Popup masuk/daftar. Datang dari scan QR warung (QR tersimpan di sesi): popup di atas halaman Scan.
     * Dari menu Masuk/Daftar: popup di atas beranda tamu. Peserta yang sudah masuk langsung ke Scan.
     */
    private function authPage(Request $request, string $modal): Response|RedirectResponse
    {
        if ($request->session()->get('participant_id')) {
            return to_route('participant.scan');
        }

        if ($request->session()->get('claim_outlet')) {
            return Inertia::render('participant/scan', [
                'modal' => $modal,
                'areas' => Area::orderBy('name')->get(['id', 'name']),
            ]);
        }

        return Inertia::render('participant/home', [
            'modal' => $modal,
            'areas' => Area::orderBy('name')->get(['id', 'name']),
            'prizes' => HomeController::guestPrizes(),
        ]);
    }

    public function register(RegisterRequest $request, DeviceService $devices): RedirectResponse
    {
        // Batas pendaftaran per IP (PRD 2.4). IP hanya sinyal: dibatasi, bukan diblokir permanen.
        $registerKey = 'participant-register:'.$request->ip();
        if (RateLimiter::tooManyAttempts($registerKey, config('participant.register_per_ip_per_day'))) {
            return back()->withErrors(['whatsapp' => 'Terlalu banyak pendaftaran dari jaringan ini. Coba lagi besok atau hubungi admin.']);
        }

        $data = $request->validated();
        $fingerprint = (string) $request->cookie(EnsureParticipantFingerprint::NAME);
        $deviceId = $request->input('device_id') ?: $request->header('X-Device-Id') ?: 'unknown-device';
        $busy = 'Perangkat ini sudah terdaftar. Silakan masuk dengan akun yang ada, atau hubungi admin bila HP berganti.';

        if ($fingerprint !== '' && Participant::where('fingerprint', $fingerprint)->exists()) {
            return back()->withErrors(['whatsapp' => $busy]);
        }
        if ($devices->ownerOf($deviceId) !== null) {
            return back()->withErrors(['whatsapp' => $busy]);
        }
        $outlet = Outlet::where('code', 'W07')->first();
        $age = now()->parse($data['birth_date'])->diffInYears(now());

        if ($age < config('participant.min_age')) {
            Reject::create([
                'reason' => 'underage',
                'outlet_id' => $outlet?->id,
                'metadata' => ['age' => $age],
                'occurred_at' => now(),
            ]);
            $devices->track($request, null, 'register_rejected');

            // Popup "Belum bisa ikut" di atas form daftar; data isian tidak disimpan.
            return back()->withErrors(['underage' => 'Kamu belum memenuhi syarat usia program ini.']);
        }

        RateLimiter::hit($registerKey, 24 * 60 * 60);

        $participant = Participant::create([
            'name' => $data['name'],
            'whatsapp' => $data['whatsapp'],
            'fingerprint' => $fingerprint !== '' ? $fingerprint : null,
            'birth_date' => $data['birth_date'],
            'area_id' => $data['area_id'],
            'travel_band' => $data['travel_band'],
            ...self::kosLocation($data),
            'pin_hash' => Hash::make($data['pin']),
            'registered_at' => now(),
        ]);

        $request->session()->put('participant_id', $participant->id);
        $devices->track($request, $participant, 'register');
        ActivityLogger::log('participant.registered', 'participant', $participant->id, [], $participant);

        return to_route('participant.persetujuan');
    }

    public function login(LoginRequest $request, DeviceService $devices): RedirectResponse
    {
        $data = $request->validated();

        // PIN 4 angka hanya 10.000 kombinasi: percobaan salah wajib dibatasi (PRD 2.1 dan FR-02).
        $loginKey = 'participant-login:'.$data['whatsapp'].'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($loginKey, config('participant.login_max_attempts'))) {
            $minutes = (int) ceil(RateLimiter::availableIn($loginKey) / 60);
            ActivityLogger::log('participant.login_locked', 'participant', null, ['whatsapp' => substr($data['whatsapp'], -4)]);

            return back()->withErrors(['pin' => "Terlalu banyak percobaan. Coba lagi dalam {$minutes} menit atau hubungi admin."]);
        }

        $participant = Participant::where('whatsapp', $data['whatsapp'])->first();

        if (! $participant || ! Hash::check($data['pin'], $participant->pin_hash)) {
            RateLimiter::hit($loginKey, config('participant.login_lock_minutes') * 60);

            Reject::create([
                'reason' => 'invalid_login',
                'outlet_id' => Outlet::where('code', 'W07')->value('id'),
                'occurred_at' => now(),
            ]);

            return back()->withErrors(['pin' => 'Nomor atau PIN belum cocok. Lupa PIN? Hubungi admin.']);
        }

        if ($participant->blocked_at) {
            return back()->withErrors(['pin' => 'Akun ini diblokir admin. Hubungi admin untuk informasi lebih lanjut.']);
        }

        RateLimiter::clear($loginKey);
        // Akun lama belum punya sidik jari: ikat ke cookie ini bila belum dipakai akun lain.
        $fingerprint = (string) $request->cookie(EnsureParticipantFingerprint::NAME);
        if ($fingerprint !== '' && ! $participant->fingerprint && ! Participant::where('fingerprint', $fingerprint)->exists()) {
            $participant->update(['fingerprint' => $fingerprint]);
        }
        $request->session()->put('participant_id', $participant->id);
        $devices->track($request, $participant, 'login');
        ActivityLogger::log('participant.login', 'participant', $participant->id, [], $participant);

        // QR yang baru dipindai sebelum masuk langsung dipakai. Tanpa QR, peserta scan papan dulu.
        $outlet = $request->session()->get('claim_outlet');

        return $outlet
            ? to_route('participant.foto', ['outlet' => $outlet])
            : to_route('participant.scan');
    }

    public function logout(Request $request): RedirectResponse
    {
        $request->session()->forget(['participant_id', 'claim_outlet', 'outlet_scanned']);
        // ID sesi baru supaya sesi lama tidak bisa dipakai lagi; login admin di sesi yang sama tetap aman.
        $request->session()->regenerate();

        return to_route('participant.home');
    }

    /**
     * Lokasi kos dari GPS peserta. Data dari browser tidak dipercaya: harus angka, di dalam kotak wilayah, dan
     * akurasinya cukup. Bila tidak valid, peserta tetap terdaftar tanpa lokasi.
     *
     * @return array{kos_lat: ?float, kos_lng: ?float, lokasi_akurasi_m: ?int, izin_lokasi_at: ?Carbon}
     */
    public static function kosLocation(array $data): array
    {
        $none = ['kos_lat' => null, 'kos_lng' => null, 'lokasi_akurasi_m' => null, 'izin_lokasi_at' => null];
        $lat = filter_var($data['kos_lat'] ?? null, FILTER_VALIDATE_FLOAT);
        $lng = filter_var($data['kos_lng'] ?? null, FILTER_VALIDATE_FLOAT);
        $acc = filter_var($data['akurasi'] ?? null, FILTER_VALIDATE_INT);
        $box = config('participant.kos_bounds');
        $valid = $lat !== false && $lng !== false && $acc !== false
            && $lat > $box['lat_min'] && $lat < $box['lat_max'] && $lng > $box['lng_min'] && $lng < $box['lng_max']
            && $acc >= 0 && $acc <= (int) config('participant.kos_max_accuracy_m');

        return $valid
            ? ['kos_lat' => round($lat, 6), 'kos_lng' => round($lng, 6), 'lokasi_akurasi_m' => $acc, 'izin_lokasi_at' => now()]
            : $none;
    }
}
