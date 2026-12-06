<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Claim;
use App\Models\DeviceEvent;
use App\Models\Participant;
use App\Models\ParticipantDevice;
use App\Models\User;
use App\Services\DeviceService;
use App\Support\ActivityLogger;
use App\Support\AdminAccess;
use App\Support\ClaimFlags;
use App\Support\ExportGuard;
use App\Support\Mask;
use App\Support\WaTemplates;
use App\Support\Pin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kelola pengguna: akun admin (tambah, ubah, aktif/nonaktif) dan peserta (lihat, ubah data, reset PIN, blokir).
 * Peserta tidak dibuat dari admin karena wajib mendaftar sendiri (persetujuan data dan batas usia).
 */
class UserController extends Controller
{
    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()->canManage(), 403);
    }

    public function index(Request $request, DeviceService $devices): Response
    {
        $tab = $request->query('tab') === 'peserta' ? 'peserta' : 'admin';
        $search = trim((string) $request->query('q'));

        $participants = $this->participantQuery($request)->paginate(25)->withQueryString();

        // Permintaan "Lupa PIN" yang belum ditangani: diminta setelah reset PIN terakhir oleh admin.
        $ids = collect($participants->items())->pluck('id');
        $requested = ActivityLog::where('action', 'pin_reset_requested')->where('subject_type', 'participant')->whereIn('subject_id', $ids)
            ->selectRaw('subject_id, max(created_at) as at')->groupBy('subject_id')->pluck('at', 'subject_id');
        $resetDone = ActivityLog::where('action', 'participant.pin_reset')->whereIn('subject_id', $ids)
            ->selectRaw('subject_id, max(created_at) as at')->groupBy('subject_id')->pluck('at', 'subject_id');
        $linked = $devices->linked($ids->all());

        return Inertia::render('admin/pengguna', [
            'tab' => $tab,
            'search' => $search,
            'me' => $request->user()->id,
            'myRole' => $request->user()->role,
            'menus' => AdminAccess::options(),
            'admins' => User::orderByDesc('is_admin')->orderBy('name')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'active' => (bool) $u->is_admin,
                'role' => $u->role,
                'role_label' => User::ROLES[$u->role] ?? User::ROLES[User::ROLE_VIEWER],
                'access' => AdminAccess::of($u),
                'created' => $u->created_at?->translatedFormat('d M Y'),
            ]),
            'participants' => collect($participants->items())->map(fn (Participant $p) => $this->participantRow(
                $p, $request, isset($requested[$p->id]) && (! isset($resetDone[$p->id]) || $requested[$p->id] > $resetDone[$p->id]),
                $this->sharesDevice($linked[$p->id] ?? []),
            )),
            'pagination' => ['current' => $participants->currentPage(), 'last' => $participants->lastPage(), 'total' => $participants->total()],
            'filters' => [
                'area' => (string) $request->query('area'), 'status' => (string) $request->query('status'),
                'mahasiswa' => (string) $request->query('mahasiswa'), 'promo' => (string) $request->query('promo'),
                'perangkat' => (string) $request->query('perangkat'),
                'sort' => (string) $request->query('sort'), 'dir' => (string) $request->query('dir'),
            ],
            'areas' => Area::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Peserta sesuai cari, filter (?area= &status=aktif|diblokir &mahasiswa=ya|tidak &promo=ya|tidak), dan urutan (?sort= &dir=).
     * Dipakai tabel dan export supaya CSV selalu sama dengan yang terlihat.
     */
    private function participantQuery(Request $request): Builder
    {
        $search = trim((string) $request->query('q'));
        $promo = fn ($q) => $q->where('is_optional_accepted', true);
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';

        return Participant::query()
            ->with(['area', 'consents'])
            ->withCount(['claims' => fn ($q) => $q->where('status', 'approved')])
            ->when($search, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->when(preg_replace('/\D/', '', $search), fn ($q, $digits) => $q->orWhere('whatsapp', 'like', "%{$digits}%"))))
            ->when($request->query('area'), fn ($q, $area) => $q->where('area_id', $area))
            ->when($request->query('status') === 'aktif', fn ($q) => $q->whereNull('blocked_at'))
            ->when($request->query('status') === 'diblokir', fn ($q) => $q->whereNotNull('blocked_at'))
            ->when($request->query('mahasiswa') === 'ya', fn ($q) => $q->where('is_student', true))
            ->when($request->query('mahasiswa') === 'tidak', fn ($q) => $q->where('is_student', false))
            ->when($request->query('promo') === 'ya', fn ($q) => $q->whereHas('consents', $promo))
            ->when($request->query('promo') === 'tidak', fn ($q) => $q->whereDoesntHave('consents', $promo))
            ->when($request->query('perangkat') === 'ganda', fn ($q) => $q->whereIn('id', DeviceService::sharedParticipantIds()))
            ->when(
                match ((string) $request->query('sort')) {
                    'name' => 'name', 'birth_date' => 'birth_date', 'registered' => 'registered_at',
                    'claims' => 'claims_count', 'caps' => 'caps',
                    'area' => Area::select('name')->whereColumn('areas.id', 'participants.area_id'),
                    default => null,
                },
                fn ($q, $column) => $q->orderBy($column, $dir)->orderBy('id', $dir),
                // Default: peserta yang diblokir di atas supaya mudah ditinjau, lalu yang terbaru.
                fn ($q) => $q->orderByRaw('blocked_at is null')->latest('id'),
            );
    }

    /** Halaman detail satu peserta: data diri, aksi, dan seluruh riwayat klaim. */
    public function showParticipant(Request $request, Participant $participant, DeviceService $devices): Response
    {
        $participant->load(['area', 'consents'])->loadCount(['claims' => fn ($q) => $q->where('status', 'approved')]);
        $requested = ActivityLog::where('action', 'pin_reset_requested')->where('subject_type', 'participant')
            ->where('subject_id', $participant->id)->max('created_at');
        $resetDone = ActivityLog::where('action', 'participant.pin_reset')->where('subject_id', $participant->id)->max('created_at');

        $linked = $devices->linked([$participant->id])[$participant->id] ?? [];
        $others = Participant::whereIn('id', array_keys($linked))->get(['id', 'name', 'whatsapp', 'blocked_at'])->keyBy('id');
        $events = DeviceEvent::where('participant_id', $participant->id);

        return Inertia::render('admin/peserta-detail', [
            'peserta' => $this->participantRow($participant, $request, $requested && (! $resetDone || $requested > $resetDone), $this->sharesDevice($linked)),
            'devices' => [
                // Lokasi HP saat daftar dan masuk (10 terakhir); tanpa lokasi bila izin ditolak.
                'locations' => (clone $events)->whereIn('event_type', ['register', 'login'])->latest('id')->limit(10)->get()
                    ->map(fn (DeviceEvent $e) => [
                        'at' => $e->occurred_at?->format('d/m/Y H:i'),
                        'type' => $e->event_type === 'register' ? 'Daftar' : 'Masuk',
                        'lat' => $e->lat !== null ? (float) $e->lat : null,
                        'lng' => $e->lng !== null ? (float) $e->lng : null,
                        'accuracy' => $e->accuracy_m,
                    ]),
                'device_ids' => (clone $events)->where('device_id', '!=', 'unknown-device')->distinct()->count('device_id'),
                'browsers' => (clone $events)->whereNotNull('browser_fp')->distinct()->count('browser_fp'),
                'last_seen' => (clone $events)->max('occurred_at') ? Carbon::parse((clone $events)->max('occurred_at'))->format('d/m/Y H:i') : null,
                'linked' => collect($linked)->map(fn (array $link, int $id) => [
                    'id' => $id,
                    'name' => $others[$id]?->name ?? 'Peserta',
                    'whatsapp' => Mask::forAdmin($others[$id]?->whatsapp),
                    'blocked' => (bool) $others[$id]?->blocked_at,
                    // Yakin: ID perangkat sama, atau sidik jari browser + jaringan sama. Mirip: sidik jari saja (bisa HP model sama).
                    'level' => $link['same_device'] || $link['same_browser_network'] ? 'yakin' : 'mirip',
                    'reasons' => array_values(array_filter([
                        $link['same_device'] ? 'ID perangkat sama' : null,
                        $link['same_browser_network'] ? 'Sidik jari browser dan jaringan sama' : null,
                        ! $link['same_device'] && ! $link['same_browser_network'] && $link['similar_browser'] ? 'Sidik jari browser mirip (bisa HP model sama)' : null,
                    ])),
                ])->sortBy(fn ($row) => $row['level'] === 'yakin' ? 0 : 1)->values(),
            ],
            'history' => Claim::with(['outlet', 'slot', 'voucher.voucherType', 'voucher.partner', 'gifts'])->where('participant_id', $participant->id)
                ->latest('submitted_at')->get()->map(fn (Claim $c) => [
                    'id' => $c->id,
                    'code' => $c->claim_code,
                    'outlet' => $c->outlet ? "{$c->outlet->code} · {$c->outlet->name}" : null,
                    'outlet_code' => $c->outlet?->code,
                    'slot' => $c->slot?->position,
                    'at' => ($c->submitted_at ?? $c->created_at)?->format('d/m/Y H:i'),
                    'status' => $c->status,
                    'flags' => ClaimFlags::labels($c->flags()),
                    'reward' => $c->voucher
                        ? ($c->voucher->voucherType?->name ?? ucfirst($c->voucher->type))
                        : match ($c->gifts->firstWhere('type', '!=', 'mystery_pack')?->type) {
                            'merchandise' => 'Merchandise',
                            'limited_edition' => 'Limited edition',
                            default => '-',
                        },
                    'voucher_code' => $c->voucher?->code,
                    'partner' => $c->voucher?->partner?->name,
                    'redeemed_at' => $c->voucher?->redeemed_at?->format('d/m/Y H:i'),
                    // Foto bukti yang diunggah mitra saat menukar voucher (lewat rute admin, tidak publik).
                    'proof_url' => $c->voucher?->proof_path ? route('admin.mitra.bukti-tukar', $c->voucher) : null,
                    'redemption' => $c->voucher
                        ? [
                            'sent' => 'Belum dikirim',
                            'redeemed' => 'Sudah ditukar',
                            'done' => 'Top up selesai',
                            'cancelled' => 'Dibatalkan',
                            'pending_data' => 'Menunggu nomor',
                            'pending' => 'Menunggu proses',
                            'needs_admin' => 'Perlu bantuan admin',
                            'rejected' => 'Ditolak',
                        ][$c->voucher->status] ?? $c->voucher->status
                        : ($c->gifts->isNotEmpty()
                            ? $c->gifts->map(fn ($g) => ['pending_address' => 'Menunggu alamat', 'ready_to_ship' => 'Siap kirim', 'shipping' => 'Diantar', 'done' => 'Selesai'][$g->status] ?? ucfirst(str_replace('_', ' ', $g->status ?? 'menunggu')))->implode(', ')
                            : '-'),
                ]),
            'areas' => Area::orderBy('name')->get(['id', 'name']),
            'canAnonymize' => $request->user()->isSuperAdmin(),
        ]);
    }

    /** Aturan sama dengan DeviceService::sharesDevice, untuk hasil linked() yang sudah dihitung. */
    private function sharesDevice(array $links): bool
    {
        return collect($links)->contains(fn ($link) => $link['same_device'] || $link['same_browser_network']);
    }

    /** Data satu peserta dalam bentuk yang sama untuk daftar dan halaman detail. */
    private function participantRow(Participant $p, Request $request, bool $pinRequested, bool $sharedDevice = false): array
    {
        return [
            'id' => $p->id,
            'name' => $p->name,
            'whatsapp' => Mask::forAdmin($p->whatsapp),
            'area_id' => $p->area_id,
            'area' => $p->area?->name,
            'birth_date' => $p->birth_date?->format('d/m/Y'),
            'is_student' => (bool) $p->is_student,
            'consent_required' => (bool) $p->consents->firstWhere('is_required_accepted', true),
            'consent_promo' => (bool) $p->consents->firstWhere('is_optional_accepted', true),
            'kos_location' => $p->kos_lat !== null && $p->kos_lng !== null ? "{$p->kos_lat}, {$p->kos_lng}" : null,
            'wa' => $request->user()->canViewFullWhatsapp() ? Mask::waLink($p->whatsapp, "Halo {$p->name}, ini admin PICKME.") : null,
            'caps' => $p->caps,
            'claims' => $p->claims_count,
            'registered' => ($p->registered_at ?? $p->created_at)?->translatedFormat('d M Y'),
            'blocked' => $p->blocked_at?->translatedFormat('d M Y H:i'),
            'blocked_reason' => $p->blocked_reason,
            'has_device' => $p->fingerprint !== null,
            'pin_requested' => $pinRequested,
            'shared_device' => $sharedDevice,
        ];
    }

    public function storeAdmin(Request $request): RedirectResponse
    {
        // Akun admin hanya dikelola super admin, supaya operator tidak bisa mengambil alih akun lain.
        abort_unless($request->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:72'],
            ...self::accessRules(),
        ], ['email.unique' => 'Email ini sudah dipakai akun lain.', 'password.min' => 'Kata sandi minimal 8 karakter.']);

        $role = $data['role'] ?? User::ROLE_OPERATOR;
        $user = User::create([...collect($data)->only(['name', 'email'])->all(), 'role' => $role, 'password' => Hash::make($data['password']), 'is_admin' => true, 'email_verified_at' => now()]);
        if (isset($data['access'])) {
            AdminAccess::save($user, $data['access']);
        }
        ActivityLogger::log('admin.created', 'admin', $user->id, ['email' => $user->email, 'access' => AdminAccess::of($user)], $request->user());

        return back()->with('status', "Admin {$user->name} ditambahkan. Berikan email dan kata sandinya secara langsung.");
    }

    public function updateAdmin(Request $request, User $user): RedirectResponse
    {
        // Akun admin hanya dikelola super admin, supaya operator tidak bisa mengambil alih akun lain.
        abort_unless($request->user()->isSuperAdmin(), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:120', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:8', 'max:72'],
            ...self::accessRules(),
        ], ['email.unique' => 'Email ini sudah dipakai akun lain.', 'password.min' => 'Kata sandi minimal 8 karakter.']);

        $update = ['name' => $data['name'], 'email' => $data['email']] + ($data['password'] ? ['password' => Hash::make($data['password'])] : []);
        // Peran sendiri tidak bisa diubah, supaya selalu ada super admin yang tersisa.
        if (isset($data['role']) && $user->id !== $request->user()->id) {
            $update['role'] = $data['role'];
        }
        $user->update($update);
        if (isset($data['access'])) {
            AdminAccess::save($user, $data['access']);
        }
        ActivityLogger::log('admin.updated', 'admin', $user->id, ['password_changed' => (bool) $data['password'], 'access' => AdminAccess::of($user)], $request->user());

        return back()->with('status', "Akun {$user->name} diperbarui.");
    }

    /** Peran dari form (super admin atau admin; viewer lama tetap diterima) dan izin per menu. */
    private static function accessRules(): array
    {
        $menus = array_keys(AdminAccess::MENUS);

        return [
            'role' => ['sometimes', Rule::in(array_keys(User::ROLES))],
            'access' => ['sometimes', 'array'],
            'access.open' => ['array'],
            'access.open.*' => ['string', Rule::in($menus)],
            'access.edit' => ['array'],
            'access.edit.*' => ['string', Rule::in($menus)],
            'access.export' => ['boolean'],
            'access.wa' => ['boolean'],
        ];
    }

    /** Aktif/nonaktifkan admin. Tidak bisa menonaktifkan diri sendiri atau admin aktif terakhir. */
    public function toggleAdmin(Request $request, User $user): RedirectResponse
    {
        // Akun admin hanya dikelola super admin, supaya operator tidak bisa mengambil alih akun lain.
        abort_unless($request->user()->isSuperAdmin(), 403);
        if ($user->is_admin) {
            if ($user->id === $request->user()->id) {
                return back()->withErrors(['admin' => 'Tidak bisa menonaktifkan akun sendiri.']);
            }
            if (User::where('is_admin', true)->count() <= 1) {
                return back()->withErrors(['admin' => 'Harus ada minimal satu admin aktif.']);
            }
        }
        $user->update(['is_admin' => ! $user->is_admin]);
        ActivityLogger::log('admin.status', 'admin', $user->id, ['active' => $user->is_admin], $request->user());

        return back()->with('status', "Akun {$user->name} ".($user->is_admin ? 'diaktifkan' : 'dinonaktifkan').'.');
    }

    public function updateParticipant(Request $request, Participant $participant): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'area_id' => ['required', 'exists:areas,id'],
        ]);
        // Status mahasiswa tidak diubah admin: hanya mahasiswa yang bisa ikut PICKME.
        $before = $participant->only(['name', 'area_id']);
        $participant->update($data);
        ActivityLogger::log('participant.updated', 'participant', $participant->id, ['from' => $before, 'to' => $data], $request->user());

        return back()->with('status', "Data peserta {$participant->name} diperbarui.");
    }

    /** Ganti nomor WhatsApp peserta, mis. karena nomor lama hilang. Hanya admin dengan hak kelola. */
    public function updateWhatsapp(Request $request, Participant $participant): RedirectResponse
    {
        abort_unless($request->user()->canManage(), 403);
        $data = $request->validate([
            'whatsapp' => ['required', 'regex:/^08[1-9][0-9]{7,10}$/', Rule::unique('participants', 'whatsapp')->ignore($participant->id)],
        ], ['whatsapp.unique' => 'Nomor ini sudah dipakai peserta lain.']);

        $before = $participant->whatsapp;
        $participant->update(['whatsapp' => $data['whatsapp']]);
        ActivityLogger::log('participant.whatsapp_changed', 'participant', $participant->id, ['from' => Mask::whatsapp($before), 'to' => Mask::whatsapp($data['whatsapp'])], $request->user());

        return back()->with('status', "Nomor WhatsApp {$participant->name} diperbarui.");
    }

    /** Anonimkan data pribadi peserta. Klaim dan hadiah tetap ada, tetapi identitas dihapus. */
    public function anonymizeParticipant(Request $request, Participant $participant): RedirectResponse
    {
        abort_unless($request->user()->isSuperAdmin(), 403);
        $participant->update([
            'name' => 'Peserta anonim',
            'whatsapp' => 'anonim-'.$participant->id,
            'birth_date' => '1970-01-01',
            'pin_hash' => Hash::make(uniqid('anon-', true)),
            'caps' => 0,
            'fingerprint' => null,
            'blocked_at' => now(),
            'blocked_reason' => 'Data dianonimkan admin',
        ]);
        $participant->consents()->delete();
        $participant->devices()->delete();
        ActivityLogger::log('participant.anonymized', 'participant', $participant->id, [], $request->user());

        return back()->with('status', 'Data peserta dianonimkan.');
    }

    /** PIN baru 4 angka, ditampilkan sekali ke admin untuk diberikan ke peserta (mis. setelah Lupa PIN). */
    public function resetParticipantPin(Request $request, Participant $participant): RedirectResponse
    {
        $this->authorizeManage($request);
        $pin = Pin::generate();
        $participant->update(['pin_hash' => Hash::make($pin)]);
        ActivityLogger::log('participant.pin_reset', 'participant', $participant->id, [], $request->user());

        return back()->with('status', "PIN sementara {$participant->name} dibuat.")->with('partner_pin', [
            'name' => $participant->name,
            'pin' => $pin,
            'wa' => Mask::waLink($participant->whatsapp, WaTemplates::render('pin_reset', ['nama' => $participant->name, 'pin' => $pin])),
        ]);
    }

    public function toggleBlock(Request $request, Participant $participant): RedirectResponse
    {
        $this->authorizeManage($request);
        if ($participant->blocked_at) {
            $participant->update(['blocked_at' => null, 'blocked_reason' => null]);
            ActivityLogger::log('participant.unblocked', 'participant', $participant->id, [], $request->user());

            return back()->with('status', "Blokir {$participant->name} dibuka.");
        }

        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']], [
            'reason.required' => 'Tulis alasan blokir.',
            'reason.min' => 'Alasan minimal 5 huruf.',
        ]);
        $participant->update(['blocked_at' => now(), 'blocked_reason' => $data['reason']]);
        ActivityLogger::log('participant.blocked', 'participant', $participant->id, ['reason' => $data['reason']], $request->user());

        return back()->with('status', "{$participant->name} diblokir.");
    }

    /** Lepaskan ikatan perangkat bila peserta ganti HP: akun bisa daftar/masuk lagi dari perangkat baru. */
    public function releaseDevice(Request $request, Participant $participant): RedirectResponse
    {
        $this->authorizeManage($request);
        $participant->update(['fingerprint' => null]);
        ParticipantDevice::where('participant_id', $participant->id)->delete();
        ActivityLogger::log('participant.device_released', 'participant', $participant->id, [], $request->user());

        return back()->with('status', "Perangkat {$participant->name} dilepaskan.");
    }

    /** Export seluruh peserta dengan kolom lengkap dan ID yang sama dengan halaman lain. */
    public function exportParticipants(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'peserta');

        return response()->streamDownload(function () use ($request) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Nama', 'WhatsApp', 'Tgl lahir', 'Area ID', 'Area', 'Latitude kos', 'Longitude kos', 'Mahasiswa',
                'Persetujuan', 'Promo', 'Tgl daftar', 'Jumlah klaim', 'Cap', 'Status', 'Terdaftar', 'Perangkat ganda']);
            $shared = DeviceService::sharedParticipantIds()->pluck('participant_id')->flip();
            $this->participantQuery($request)->chunk(500, function ($rows) use ($out, $shared) {
                foreach ($rows as $p) {
                    fputcsv($out, [
                        $p->id, $p->name, $p->whatsapp,
                        $p->birth_date?->format('Y-m-d'), $p->area_id, $p->area?->name, $p->kos_lat, $p->kos_lng,
                        $p->is_student ? 'Ya' : 'Tidak',
                        $p->consents->firstWhere('is_required_accepted', true) ? 'Ya' : 'Tidak',
                        $p->consents->firstWhere('is_optional_accepted', true) ? 'Ya' : 'Tidak',
                        ($p->registered_at ?? $p->created_at)?->format('Y-m-d H:i'),
                        $p->claims()->count(), $p->caps, $p->blocked_at ? 'Diblokir' : 'Aktif', $p->created_at?->format('Y-m-d H:i'),
                        $shared->has($p->id) ? 'Ya' : 'Tidak',
                    ]);
                }
            });
            fclose($out);
        }, 'peserta.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
