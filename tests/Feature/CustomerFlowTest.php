<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Claim;
use App\Models\DeviceEvent;
use App\Models\Gift;
use App\Models\MysteryAccess;
use App\Models\MysteryPrize;
use App\Models\Outlet;
use App\Models\PackCode;
use App\Models\PackScan;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\Setting;
use App\Models\Slot;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherType;
use App\Services\PackCodeService;
use App\Services\RewardCreationService;
use App\Services\SlotAssignmentService;
use App\Support\ClaimFlags;
use App\Support\ProgramParameters;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\DemoPackCodeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CustomerSeeder::class);
        Storage::fake('local');

        // Tanda acak dan foto pertama dimatikan supaya hasil test pasti; tiap tanda diuji tersendiri.
        config([
            'participant.flags.first_photo' => false,
            'participant.flags.random_sample_percent' => 0,
        ]);
    }

    private function register(string $birthDate = '2000-01-01', string $whatsapp = '081234567890'): array
    {
        return [
            'name' => 'Sakinah',
            'whatsapp' => $whatsapp,
            'birth_date' => $birthDate,
            'area_id' => Area::first()->id,
            'pin' => '4826',
            'pin_confirmation' => '4826',
            'device_id' => 'test-device-'.$whatsapp,
        ];
    }

    /** Peserta yang sudah daftar, setuju, dan menjawab mahasiswa. */
    private function readyParticipant(string $whatsapp = '081234567890'): Participant
    {
        $this->post('/participant/daftar', $this->register(whatsapp: $whatsapp));
        $this->post('/participant/persetujuan', ['accepted' => true, 'truthful' => true]);
        $this->post('/participant/mahasiswa', ['is_student' => true]);

        return Participant::where('whatsapp', $whatsapp)->firstOrFail();
    }

    private function photo(int $gray = 120, int $seed = 0): UploadedFile
    {
        $png = imagecreatetruecolor(200, 200);
        imagefill($png, 0, 0, imagecolorallocate($png, $gray, $gray, $gray));
        if ($seed) {
            // Pola berbeda supaya hash visual tidak mirip foto lain.
            mt_srand($seed);
            for ($i = 0; $i < 40; $i++) {
                $c = imagecolorallocate($png, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
                imagefilledrectangle($png, mt_rand(0, 180), mt_rand(0, 180), mt_rand(20, 200), mt_rand(20, 200), $c);
            }
        }
        ob_start();
        imagepng($png);
        $bytes = ob_get_clean();
        imagedestroy($png);

        return UploadedFile::fake()->createWithContent('bungkus.png', $bytes)->mimeType('image/png');
    }

    /** Satu QR bungkus rokok baru untuk warung (wajib di setiap kirim foto klaim). */
    private function packCode(string $outlet = 'W07'): string
    {
        $warung = Outlet::firstOrCreate(['code' => $outlet], ['name' => 'Warung '.$outlet, 'area_id' => Area::first()->id, 'status' => 'active']);
        app(PackCodeService::class)->generate($warung, 1, 'test-'.$outlet);

        return PackCode::latest('id')->value('code');
    }

    private function uploadPhoto(int $gray = 120, int $seed = 0): Claim
    {
        $this->get('/participant/foto');
        $this->post('/participant/foto', ['photo' => $this->photo($gray, $seed), 'outlet' => 'W07', 'pack_code' => $this->packCode()])->assertRedirect('/participant/slot');

        // Papan slot: kode di balik slot yang ditunjuk dimasukkan, baru hadiah terbentuk.
        $claim = Claim::latest('id')->firstOrFail();
        // Kode hadiah tidak dikirim ke HP: dibaca dari kotak gosok di papan.
        $this->get('/participant/slot')->assertInertia(fn ($page) => $page->where('claim.slot.position', $claim->slot->position)->where('claim.slot.code', null));
        $this->post('/participant/slot', ['code' => $claim->slot->code])->assertRedirect('/participant/klaim/berhasil');

        return $claim->fresh();
    }

    public function test_underage_registration_is_rejected_without_saving_participant(): void
    {
        $response = $this->post('/participant/daftar', $this->register(now()->subYears(10)->toDateString()));

        $response->assertSessionHasErrors('underage');
        $this->assertDatabaseMissing('participants', ['whatsapp' => '081234567890']);
        $this->assertDatabaseHas('rejects', ['reason' => 'underage']);
    }

    public function test_full_claim_flow_creates_reward_and_adds_cap(): void
    {
        $this->prizesAre('voucher');
        $this->post('/participant/daftar', $this->register())->assertRedirect('/participant/persetujuan');
        $participant = Participant::firstOrFail();
        $this->assertSame('Sakinah', $participant->name);

        // Tanpa QR yang dipindai, setelah setuju peserta scan papan dulu sebelum foto bungkus.
        $this->post('/participant/persetujuan', ['accepted' => true, 'truthful' => true])->assertRedirect('/participant/scan');
        // Belum menjawab pertanyaan mahasiswa: klaim ditahan, lalu lanjut ke foto setelah menjawab "ya".
        $this->get('/participant/foto?outlet=W07')->assertRedirect('/participant/mahasiswa');
        $this->post('/participant/mahasiswa', ['is_student' => true])->assertRedirect('/participant/foto?outlet=W07');

        $this->assertDatabaseCount('claims', 0);
        $claim = $this->uploadPhoto();

        // Foto diterima: kode slot langsung dipakai tanpa input kode dan tanpa persetujuan admin.
        $this->assertNull($claim->flag);
        $this->assertMatchesRegularExpression('/^KLM\d{4}$/', $claim->claim_code);
        $this->assertDatabaseHas('claim_photos', ['claim_id' => $claim->id]);
        $this->assertSame($claim->slot->code, $claim->code);
        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertSame('used', $claim->fresh()->slot->status);
        $this->assertSame(1, $participant->fresh()->caps);

        $this->get('/participant/klaim/berhasil')->assertOk()->assertInertia(fn ($page) => $page
            ->component('participant/klaim-berhasil')
            ->where('mystery', null)
            ->has('reward.status_label')
            ->where('claim.claim_code', $claim->claim_code)
        );
        $this->get('/participant/hadiah')->assertOk()->assertInertia(fn ($page) => $page
            ->component('participant/hadiah')
            ->where('approvedClaims', 1)
            ->has('rewards', 1)
        );
        if ($voucher = Voucher::where('claim_id', $claim->id)->first()) {
            $this->get("/participant/voucher/{$voucher->code}")->assertOk()->assertInertia(fn ($page) => $page
                ->component('participant/voucher')
                ->has('reward.status_label')
            );
        }
    }

    /** Hadiah semua slot papan W07 diganti, mis. token: klaim bertanda hanya ditahan untuk token listrik. */
    private function prizesAre(string $type): void
    {
        Slot::query()->update(['prize_type' => $type]);
    }

    public function test_participant_gets_prizes_opened_by_admin_first(): void
    {
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $galon = VoucherType::create(['name' => 'Galon', 'value' => 20000, 'quantity' => 3, 'fulfillment' => 'mitra']);
        $slots = $outlet->board->slots()->orderBy('id')->get();
        Slot::whereKey($slots->modelKeys())->update(['prize_type' => 'merch', 'voucher_type_id' => null, 'status' => 'empty']);
        Claim::whereIn('slot_id', $slots->modelKeys())->update(['slot_id' => null]);
        Slot::whereKey($slots->take(3)->modelKeys())->update(['prize_type' => 'voucher', 'voucher_type_id' => $galon->id]);

        // Admin hanya membuka voucher galon: peserta selalu mendapat kotak galon walau papan berisi 22 merchandise.
        $admin = User::factory()->create(['is_admin' => true, 'role' => 'super_admin']);
        $this->actingAs($admin)->post('/admin/pengaturan/hadiah-dibuka', ['all' => false, 'keys' => []])->assertSessionHasErrors('keys');
        $this->actingAs($admin)->post('/admin/pengaturan/hadiah-dibuka', ['all' => false, 'keys' => ["type:{$galon->id}"]])->assertSessionHasNoErrors();
        $this->assertTrue(ActivityLog::where('action', 'settings.open_prizes')->exists());
        auth()->logout();

        $service = app(SlotAssignmentService::class);
        $participant = Participant::create(['name' => 'Uji', 'whatsapp' => '081277776666', 'birth_date' => '2000-01-01', 'area_id' => Area::first()->id, 'pin_hash' => 'x']);
        foreach (range(1, 3) as $i) {
            $claim = $service->createClaim($participant, $outlet);
            $slot = $service->assignToClaim($claim)['claim']->slot;
            $this->assertSame($galon->id, $slot->voucher_type_id);
            $slot->update(['status' => 'used']);
        }

        // Galon habis di warung ini: peserta tetap dapat sisa kotak lain, tidak gagal klaim.
        $claim = $service->createClaim($participant, $outlet);
        $this->assertSame('merch', $service->assignToClaim($claim)['claim']->slot->prize_type);
    }

    public function test_failed_claims_do_not_use_the_daily_limit(): void
    {
        $participant = $this->readyParticipant();
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $service = app(SlotAssignmentService::class);
        $service->createClaim($participant, $outlet);
        $service->createClaim($participant, $outlet);

        // Foto tidak terkirim dan slot tidak dapat: klaim draf tidak memakan jatah klaim harian.
        $this->assertSame(0, Participant::claimsTodayOf($participant->id));
        $this->get('/participant/foto')->assertOk();
    }

    public function test_claim_with_photo_but_no_slot_resumes_without_a_new_photo(): void
    {
        $participant = $this->readyParticipant();
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $claim = app(SlotAssignmentService::class)->createClaim($participant, $outlet);
        $claim->photo()->create(['path' => "claims/{$claim->id}.jpg", 'perceptual_hash' => '0000000000000000', 'brightness' => 120]);

        // Foto sudah terkirim: peserta diarahkan ke papan, bukan memfoto ulang dan memakai QR bungkus baru.
        $this->get('/participant/foto')->assertRedirect('/participant/slot');
        $this->get('/participant/slot')->assertOk()->assertInertia(fn ($page) => $page
            ->component('participant/slot')
            ->where('claim.id', $claim->id)
            ->has('claim.slot.position')
        );
    }

    public function test_photo_drafts_can_be_finished_after_scan_and_become_two_caps(): void
    {
        $participant = $this->readyParticipant();
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $service = app(SlotAssignmentService::class);
        $drafts = collect([1, 2])->map(function (int $i) use ($participant, $outlet, $service) {
            $claim = $service->createClaim($participant, $outlet);
            $claim->photo()->create(['path' => "claims/{$claim->id}.jpg", 'perceptual_hash' => str_repeat((string) $i, 16), 'brightness' => 120]);

            return $claim;
        });

        // Seperti kasus production: dua foto tersimpan, belum dapat kotak, tidak memakan batas harian.
        $this->assertSame(0, Participant::claimsTodayOf($participant->id));

        foreach ([1, 2] as $round) {
            // Scan QR papan warung: sistem mendeteksi draf berfoto dan membuka papan, bukan kamera foto.
            $this->post('/participant/scan', ['code' => 'W07'])->assertRedirect('/participant/foto?outlet=W07');
            $this->get('/participant/foto')->assertRedirect('/participant/slot');
            $this->get('/participant/slot')->assertInertia(fn ($page) => $page
                ->component('participant/slot')
                ->has('claim.slot.position')
            );

            $claim = $participant->claims()->where('status', 'draft')->latest()->with('slot')->firstOrFail();
            $slotCode = $claim->slot->code;
            $this->post('/participant/slot', ['code' => $slotCode])->assertRedirect('/participant/klaim/berhasil');

            $this->assertSame($round, $participant->fresh()->caps);
            $this->assertSame('approved', $claim->fresh()->status);
            $this->assertSame($slotCode, $claim->fresh()->slot->code);
        }

        $this->assertSame(2, Participant::claimsTodayOf($participant->id));
        $this->assertSame(2, $participant->claims()->where('status', 'approved')->count());
        // Kode klaim draf lama tidak berubah.
        $this->assertEqualsCanonicalizing($drafts->pluck('claim_code')->all(), $participant->claims()->pluck('claim_code')->all());
    }

    public function test_forms_are_rate_limited(): void
    {
        // Form masuk: 20 kiriman per menit per jaringan, lalu ditahan dengan pesan (bukan halaman error).
        foreach (range(1, 20) as $i) {
            $this->post('/participant/masuk', ['whatsapp' => '081200000000', 'pin' => '0000'])->assertSessionDoesntHaveErrors('throttle');
        }
        $this->post('/participant/masuk', ['whatsapp' => '081200000000', 'pin' => '0000'])
            ->assertStatus(303)->assertSessionHasErrors('throttle');
        // JSON (cek QR bungkus dsb.): 429.
        $this->postJson('/participant/masuk', ['whatsapp' => '081200000000', 'pin' => '0000'])->assertStatus(429);

        // Setelah 1 menit boleh lagi.
        $this->travel(61)->seconds();
        $this->post('/participant/masuk', ['whatsapp' => '081200000000', 'pin' => '0000'])->assertSessionDoesntHaveErrors('throttle');

        // Form lain (peserta yang sudah masuk): 60 kiriman per menit per akun.
        $this->post('/participant/daftar', $this->register());
        foreach (range(1, 60) as $i) {
            $this->post('/participant/scan', ['code' => 'X'])->assertSessionDoesntHaveErrors('throttle');
        }
        $this->post('/participant/scan', ['code' => 'X'])->assertSessionHasErrors('throttle');
    }

    public function test_consent_needs_both_required_checks(): void
    {
        $this->post('/participant/daftar', $this->register());
        $this->post('/participant/persetujuan', ['accepted' => true])->assertSessionHasErrors('accepted');
        $this->post('/participant/persetujuan', ['accepted' => true, 'truthful' => true])->assertSessionHasNoErrors();
    }

    public function test_flagged_voucher_claim_is_approved_directly(): void
    {
        $this->readyParticipant();
        $this->prizesAre('voucher');
        $claim = $this->uploadPhoto(gray: 10);
        $this->assertContains('dark_photo', $claim->flags());

        $this->assertSame('approved', $claim->fresh()->status);
        $this->assertContains('dark_photo', $claim->fresh()->flags());
    }

    public function test_token_reward_tells_participant_to_fill_meter_number(): void
    {
        $this->readyParticipant();
        $this->prizesAre('token');
        $claim = $this->uploadPhoto(seed: 31);

        $this->get('/participant/klaim/berhasil')->assertInertia(fn ($page) => $page
            ->where('reward.follow_up.title', 'Lengkapi data token listrik')
            ->where('reward.action', 'Isi nomor'));
        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page
            ->where('rewards.0.follow_up.title', 'Lengkapi data token listrik'));
    }

    public function test_voucher_reward_needs_no_follow_up(): void
    {
        $this->readyParticipant();
        $this->prizesAre('voucher');
        $claim = $this->uploadPhoto(seed: 32);

        $this->get('/participant/klaim/berhasil')->assertInertia(fn ($page) => $page->where('reward.follow_up', null));
    }

    public function test_flagged_claim_is_approved_directly_and_keeps_its_flag(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('token');
        $claim = $this->uploadPhoto(gray: 10);
        $this->assertSame(['dark_photo'], $claim->flags());

        $claim->refresh();
        $this->assertSame('approved', $claim->status);
        $this->assertSame(['dark_photo'], $claim->flags());
        $this->assertSame('used', $claim->slot->status);
        $this->assertTrue(Voucher::where('claim_id', $claim->id)->exists());
    }

    public function test_rejected_claims_never_add_caps_or_ranking(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('voucher');

        // Kode slot salah: klaim ditolak di layar Ambil slot, tetap draf tanpa cap.
        $this->get('/participant/foto');
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 71), 'outlet' => 'W07', 'pack_code' => $this->packCode()])->assertRedirect('/participant/slot');
        $this->post('/participant/slot', ['code' => 'ZZZZZZ'])->assertSessionHasErrors('code');
        $claim = Claim::latest('id')->firstOrFail();
        $this->assertNotSame('approved', $claim->status);
        $this->assertNull($claim->cap_at);

        // Klaim berstatus ditolak tidak bisa diberi cap, juga bila diminta langsung.
        $claim->update(['status' => 'rejected']);
        app(RewardCreationService::class)->grantCap($claim);
        $this->assertNull($claim->fresh()->cap_at);

        $this->assertSame(0, $participant->fresh()->caps);
        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page->has('leaderboard.total', 0));
    }

    public function test_token_cap_counts_immediately_after_claim(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('token');
        $claim = $this->uploadPhoto(seed: 41);

        // Token listrik butuh proses admin, tetapi cap dihitung saat klaim berhasil.
        $this->assertSame(1, $participant->fresh()->caps);
        $this->assertNotNull($claim->fresh()->cap_at);
        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page->where('leaderboard.total.0.caps', 1));

        // Admin menyelesaikan token tidak menambah cap kedua.
        $voucher = Voucher::where('claim_id', $claim->id)->firstOrFail();
        $voucher->update(['status' => 'pending_process']);
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post("/admin/pemenuhan/token/{$voucher->id}/berhasil", ['reference' => 'REF123']);

        $this->assertSame(1, $participant->fresh()->caps);
    }

    public function test_merch_cap_counts_immediately_after_claim(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('merch');
        $claim = $this->uploadPhoto(seed: 42);

        // Merchandise diambil di warung tempat klaim: tanpa alamat, langsung selesai, cap dihitung.
        $this->assertSame(1, $participant->fresh()->caps);
        $this->assertSame('done', $claim->fresh()->gifts->first()->status);
        $this->assertNotNull($claim->fresh()->cap_at);
    }

    public function test_similar_photo_is_noted_and_claims_are_never_held(): void
    {
        config(['participant.flags.first_photo' => true, 'participant.flags.random_sample_percent' => 100]);
        $this->readyParticipant();

        // Tanpa persetujuan admin: tanda pemeriksaan (foto pertama, sampel acak) tidak dibuat dan klaim langsung berhasil.
        $first = $this->uploadPhoto(seed: 7);
        $this->assertSame('approved', $first->status);
        $this->assertSame([], array_values(array_intersect(['first_photo', 'random_sample'], $first->flags())));

        $second = $this->uploadPhoto(seed: 7);
        $this->assertContains('similar_photo', $second->flags());
        $this->assertSame('approved', $second->status);
        // Tidak ada slot yang ditahan.
        $this->assertSame(0, Slot::where('status', 'held')->count());
    }

    public function test_old_board_page_redirects_home_and_home_shows_participant_summary(): void
    {
        $this->readyParticipant();
        $this->prizesAre('voucher');
        $this->uploadPhoto(seed: 3);

        $this->get('/participant/papan')->assertRedirect('/participant');
        $this->get('/participant')->assertInertia(fn ($page) => $page
            ->component('participant/home')
            ->where('me.caps', 1)
            ->where('me.claims_today', 1)
            ->where('me.rank', 1)
            ->where('me.last_outlet', 'W07')
        );
        $this->get('/participant/profil')->assertInertia(fn ($page) => $page
            ->component('participant/profil')
            // PIN diubah lewat WhatsApp admin, bukan di aplikasi.
            ->where('adminWhatsapp', config('participant.admin_whatsapp'))
            ->where('me.whatsapp', '08** **** 7890')
            ->where('me.is_student', true)
        );
    }

    public function test_third_claim_on_the_same_day_is_refused(): void
    {
        $this->readyParticipant();
        $this->uploadPhoto(seed: 1);
        $this->uploadPhoto(seed: 2);

        $this->get('/participant/foto')->assertRedirect('/participant')->assertSessionHasErrors('limit');
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 3), 'outlet' => 'W07', 'pack_code' => $this->packCode()])->assertSessionHasErrors('limit');
        $this->assertDatabaseCount('claims', 2);
    }

    public function test_rejected_claims_do_not_count_and_limit_resets_next_day(): void
    {
        $this->readyParticipant();
        $first = $this->uploadPhoto(seed: 1);
        $this->uploadPhoto(seed: 2);
        $this->get('/participant/foto')->assertRedirect('/participant');

        // Klaim yang ditolak tidak memakan jatah hari ini.
        $first->update(['status' => 'rejected']);
        $this->get('/participant/foto')->assertOk();

        // Besok jatah kembali penuh.
        $first->update(['status' => 'approved']);
        $this->get('/participant/foto')->assertRedirect('/participant');
        $this->travel(1)->days();
        $this->get('/participant/foto')->assertOk();
    }

    public function test_daily_claim_limit_can_be_turned_off(): void
    {
        config(['participant.daily_claim_limit' => 0]);
        $this->readyParticipant();
        $this->uploadPhoto(seed: 1);
        $this->uploadPhoto(seed: 2);

        $this->get('/participant/foto')->assertOk();
        $this->assertDatabaseCount('claims', 2);
    }

    public function test_daily_claim_limit_switch_off_keeps_the_number(): void
    {
        config(['participant.daily_claim_limit' => 2, 'participant.daily_claim_limit_enabled' => 0]);
        $this->readyParticipant();
        $this->uploadPhoto(seed: 1);
        $this->uploadPhoto(seed: 2);
        $this->get('/participant/foto')->assertOk();

        config(['participant.daily_claim_limit_enabled' => 1]);
        $this->get('/participant/foto')->assertRedirect('/participant');
    }

    public function test_claim_from_a_device_used_by_another_account_is_flagged(): void
    {
        // Akun lain pernah masuk dari HP yang sama (ID perangkat sama dengan yang dipakai readyParticipant).
        $other = Participant::create(['name' => 'Akun Lain', 'whatsapp' => '081299990000', 'birth_date' => '2000-01-01', 'area_id' => Area::first()->id, 'pin_hash' => 'x']);
        DeviceEvent::create(['participant_id' => $other->id, 'device_id' => 'test-device-081234567890', 'event_type' => 'login', 'ip' => '10.1.1.1', 'occurred_at' => now()]);

        $this->readyParticipant();
        $claim = $this->uploadPhoto(seed: 1);
        $this->assertContains('shared_device', $claim->flags());
        $this->assertContains('Perangkat sama dengan akun lain', ClaimFlags::labels($claim->flags()));
    }

    public function test_claim_from_own_device_is_not_flagged(): void
    {
        $this->readyParticipant();
        $this->assertNotContains('shared_device', $this->uploadPhoto(seed: 1)->flags());
    }

    public function test_browser_fingerprint_is_stored_only_when_valid(): void
    {
        $this->post('/participant/daftar', $this->register(whatsapp: '081277770001') + ['browser_fp' => 'abc123def456']);
        // Daftar kedua dari klien yang sama ditolak, tapi kejadiannya tetap dicatat (tanpa sidik jari yang tidak valid).
        $this->post('/participant/daftar', ['browser_fp' => '<script>'] + $this->register(whatsapp: '081277770002'));
        $fps = DeviceEvent::pluck('browser_fp')->all();
        $this->assertContains('abc123def456', $fps);
        $this->assertNotContains('<script>', $fps);
    }

    public function test_pack_qr_check_gives_each_notification(): void
    {
        $this->readyParticipant();
        $mine = $this->packCode('W07');
        $other = $this->packCode('W01');
        $check = fn ($code) => $this->postJson('/participant/qr-bungkus', ['code' => $code, 'outlet' => 'W07'])->assertOk()->json();

        $this->assertSame('ok', $check($mine)['state']);
        $this->assertSame('unreadable', $check(null)['state']);
        $this->assertSame('outlet_qr', $check(url('W07'))['state']);
        $this->assertSame('unknown', $check('PKR-ZZZZZZZZZZ')['state']);
        $wrong = $check($other);
        $this->assertSame('wrong_outlet', $wrong['state']);
        $this->assertStringContainsString('W01', $wrong['message']);
        // Pemindaian pertama yang valid langsung mengunci QR ke peserta ini; setiap percobaan tercatat.
        $this->assertSame('reserved', PackCode::where('code', $mine)->value('status'));
        $this->assertSame(5, PackScan::count());
    }

    public function test_warung_without_pack_qr_requirement_claims_with_photo_only(): void
    {
        $this->readyParticipant();
        $w07 = Outlet::where('code', 'W07')->firstOrFail();
        PackCodeService::setRequired($w07->id, false);
        $this->withSession(['claim_outlet' => 'W07']);

        $this->get('/participant/foto')->assertInertia(fn ($page) => $page->where('packRequired', false));
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 91), 'outlet' => 'W07'])->assertRedirect('/participant/slot');
        $this->assertDatabaseCount('claims', 1);
        $this->assertSame(0, PackScan::count());

        // Wajib lagi: tanpa QR ditolak.
        PackCodeService::setRequired($w07->id, true);
        $this->get('/participant/foto')->assertInertia(fn ($page) => $page->where('packRequired', true));
    }

    public function test_pack_qr_is_required_single_use_and_bound_to_its_warung(): void
    {
        $this->readyParticipant();
        config(['participant.daily_claim_limit' => 10]);
        $photo = fn (int $seed, array $extra) => $this->post('/participant/foto', ['photo' => $this->photo(seed: $seed), 'outlet' => 'W07'] + $extra);

        // Wajib: tanpa QR, QR warung lain, atau kode asal-asalan ditolak dan tidak membuat klaim.
        $photo(81, [])->assertSessionHasErrors('pack_code');
        $photo(82, ['pack_code' => $this->packCode('W01')])->assertSessionHasErrors('pack_code');
        $photo(83, ['pack_code' => 'PKR-ZZZZZZZZZZ'])->assertSessionHasErrors('pack_code');
        $this->assertDatabaseCount('claims', 0);

        // QR warung sendiri: klaim berhasil dan QR terkunci ke klaim ini.
        $code = $this->packCode('W07');
        $photo(84, ['pack_code' => $code])->assertRedirect('/participant/slot');
        $claim = Claim::latest('id')->firstOrFail();
        $pack = PackCode::where('code', $code)->firstOrFail();
        $this->assertSame(['used', $claim->id], [$pack->status, $pack->claim_id]);
        $this->assertSame($code, $claim->packCode?->code);

        // Sekali pakai: QR yang sama ditolak untuk klaim berikutnya.
        $photo(85, ['pack_code' => $code])->assertSessionHasErrors('pack_code');
        $this->assertDatabaseCount('claims', 1);
        $this->assertSame('used', $this->postJson('/participant/qr-bungkus', ['code' => $code])->json('state'));

        // Isian warung dari HP tidak bisa memindahkan klaim: warung hasil scan papan (sesi) yang dipakai.
        $this->withSession(['claim_outlet' => 'W07']);
        $photo(86, ['pack_code' => $this->packCode('W01'), 'outlet' => 'W01'])->assertSessionHasErrors('pack_code');

        $this->assertEqualsCanonicalizing(
            ['unreadable', 'wrong_outlet', 'unknown', 'ok', 'used', 'used', 'wrong_outlet'],
            PackScan::pluck('result')->all(),
        );
    }

    public function test_pack_qr_cannot_be_tried_by_a_second_account(): void
    {
        $this->readyParticipant();
        $me = Participant::where('whatsapp', '081234567890')->firstOrFail();
        $code = $this->packCode('W07');
        $friend = Participant::create(['name' => 'Teman', 'whatsapp' => '081288880001', 'birth_date' => '2000-01-01', 'area_id' => Area::first()->id, 'pin_hash' => 'x']);
        $w07 = Outlet::where('code', 'W07')->firstOrFail();
        $packs = app(PackCodeService::class);

        // Saya memindai duluan: QR terkunci ke saya.
        $this->assertSame('ok', $this->postJson('/participant/qr-bungkus', ['code' => $code])->json('state'));
        $this->assertSame($me->id, PackCode::where('code', $code)->value('participant_id'));

        // Akun lain mencoba QR yang sama: ditolak sebagai sudah dipakai, tidak bisa mencoba lagi.
        $this->assertSame('used', $packs->check($code, $w07, $friend, reserve: true)[0]);
        $this->assertSame('used', $packs->check($code, $w07, $friend, reserve: true)[0]);
        $this->assertSame($me->id, PackCode::where('code', $code)->value('participant_id'));

        // Saya (pemilik) tetap bisa memindai ulang dan mengirim foto.
        $this->assertSame('ok', $this->postJson('/participant/qr-bungkus', ['code' => $code])->json('state'));
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 95), 'outlet' => 'W07', 'pack_code' => $code])->assertRedirect('/participant/slot');
        $this->assertSame('used', PackCode::where('code', $code)->value('status'));
    }

    public function test_pack_qr_tried_by_another_account_flags_the_claim(): void
    {
        $code = $this->packCode('W07');
        $other = Participant::create(['name' => 'Teman', 'whatsapp' => '081288880000', 'birth_date' => '2000-01-01', 'area_id' => Area::first()->id, 'pin_hash' => 'x']);
        PackScan::create(['participant_id' => $other->id, 'code' => $code, 'result' => 'ok']);

        $this->readyParticipant();
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 91), 'outlet' => 'W07', 'pack_code' => $code])->assertRedirect('/participant/slot');
        $this->assertContains('pack_tried_by_others', Claim::latest('id')->firstOrFail()->flags());
    }

    public function test_dummy_pack_seeder_gives_each_warung_its_own_codes(): void
    {
        $this->seed(DemoPackCodeSeeder::class);
        $this->seed(DemoPackCodeSeeder::class);
        $active = Outlet::whereNull('archived_at')->count();
        $this->assertSame($active * DemoPackCodeSeeder::PER_OUTLET, PackCode::count());
        $this->assertSame($active, PackCode::distinct()->count('outlet_id'));
        $this->assertSame(PackCode::count(), PackCode::distinct()->count('code'));
    }

    public function test_consent_is_required_before_claiming(): void
    {
        $this->post('/participant/daftar', $this->register());
        Participant::first()->update(['is_student' => true]);

        $this->get('/participant/foto?outlet=W07')->assertRedirect('/participant/persetujuan');
    }

    public function test_paused_program_or_outlet_blocks_photo_submit_and_creates_nothing(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('voucher');
        $this->get('/participant/foto');

        // Seluruh program dijeda: kirim foto ditolak, tidak ada klaim, voucher, atau cap baru.
        Setting::put('program_paused', '1');
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 61), 'outlet' => 'W07', 'pack_code' => $this->packCode()])
            ->assertRedirect('/participant')->assertSessionHasErrors('claim');
        $this->assertSame(0, Claim::count());
        $this->assertSame(0, Voucher::count());
        $this->assertSame(0, $participant->fresh()->caps);

        // Hanya titik W07 yang dijeda: hasilnya sama.
        Setting::put('program_paused', '0');
        Outlet::where('code', 'W07')->update(['status' => 'paused']);
        $this->post('/participant/foto', ['photo' => $this->photo(seed: 62), 'outlet' => 'W07', 'pack_code' => $this->packCode()])->assertSessionHasErrors('claim');
        $this->assertSame(0, Claim::count());

        // Dilanjutkan: klaim berjalan normal lagi.
        Outlet::where('code', 'W07')->update(['status' => 'active']);
        $this->uploadPhoto(seed: 63);
        $this->assertSame(1, $participant->fresh()->caps);
    }

    public function test_paused_program_blocks_claim_screens(): void
    {
        $this->readyParticipant();
        Setting::put('program_paused', '1');

        $this->get('/participant/foto')->assertRedirect('/participant')->assertSessionHasErrors('claim');
    }

    public function test_logged_in_participant_must_scan_again_before_photo(): void
    {
        $this->readyParticipant();

        // Halaman Scan selalu tampil, juga setelah QR terbaca sebelumnya.
        $this->get('/participant/scan')->assertOk();
        $this->get('/w07');
        $this->get('/participant/scan')->assertOk();

        // Baru setelah QR benar-benar terbaca di sesi ini peserta masuk ke foto.
        $this->post('/participant/scan', ['code' => 'W07'])->assertRedirect('/participant/foto?outlet=W07');

        // Setelah keluar: kembali ke beranda tamu dan warung yang terbaca dilupakan.
        $this->post('/participant/keluar')->assertRedirect('/participant');
        $this->get('/participant')->assertInertia(fn ($page) => $page->missing('me')->where('auth.participant', null));
        $this->get('/participant/scan')->assertOk();
    }

    public function test_returning_participant_still_scans_qr_before_photo(): void
    {
        $this->readyParticipant();
        $this->uploadPhoto(seed: 41);

        // Keluar lalu masuk lagi: scan tetap ditampilkan, warung klaim terakhir tidak dipakai otomatis.
        $this->post('/participant/keluar');
        $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '4826'])->assertRedirect('/participant/scan');
        $this->get('/participant/scan')->assertOk();
    }

    public function test_student_question_and_blocked_notice_are_popups_on_scan(): void
    {
        $this->readyParticipant();

        // Pertanyaan mahasiswa dirender sebagai popup di halaman scan, bukan halaman sendiri.
        $this->get('/participant/mahasiswa')->assertInertia(fn ($page) => $page
            ->component('participant/scan')
            ->where('student', true));
        $this->get('/participant/mahasiswa/khusus')->assertInertia(fn ($page) => $page
            ->component('participant/scan')
            ->where('studentBlocked', true));
    }

    public function test_register_and_login_do_not_read_location(): void
    {
        // Lokasi HP tidak diminta: daftar dan masuk cukup dengan isian form; lokasi peserta dari Area kos.
        $this->post('/participant/daftar', $this->register())->assertSessionHasNoErrors();
        $p = Participant::where('whatsapp', '081234567890')->firstOrFail();
        $this->assertNull($p->kos_lat);
        $this->assertNull($p->izin_lokasi_at);
        $this->assertSame(Area::first()->id, $p->area_id);
        $this->post('/participant/keluar');

        // Koordinat yang tetap dikirim browser diabaikan.
        $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '4826', 'lat' => '-6.98', 'lng' => '107.64', 'akurasi' => '20'])->assertSessionHasNoErrors();
        $this->assertSame($p->id, session('participant_id'));
        $this->assertFalse(DeviceEvent::where('participant_id', $p->id)->whereNotNull('lat')->exists());
    }

    public function test_min_age_follows_cms_setting(): void
    {
        Setting::put('param.participant.min_age', 18);
        ProgramParameters::apply();
        $this->get('/participant')->assertInertia(fn ($page) => $page->where('minAge', 18));
        $this->post('/participant/daftar', $this->register(now()->subYears(17)->toDateString()))->assertSessionHasErrors('underage');
        $this->post('/participant/daftar', $this->register(now()->subYears(18)->subDay()->toDateString()))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('participants', ['whatsapp' => '081234567890']);
    }

    public function test_map_shows_pinned_outlets_and_voucher_partners(): void
    {
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $outlet->update(['lat' => -6.97, 'lng' => 107.63]);
        $partner = Partner::create(['name' => 'Kopi Peta', 'type' => 'umum', 'status' => 'active', 'lat' => -6.971, 'lng' => 107.631]);
        Partner::create(['name' => 'Tanpa Titik', 'type' => 'umum', 'status' => 'active']);

        // Peta terbuka untuk tamu; hanya titik yang sudah diisi yang tampil.
        $this->get('/participant/peta')->assertInertia(fn ($page) => $page->component('participant/peta')
            ->where('outlets.0.code', 'W07')
            ->where('outlets.0.label', '07')
            ->where('outlets.0.total', 25)
            ->has('partners', 1)
            ->where('partners.0.name', $partner->name)
            ->where('campus.short', 'TU'));
    }

    public function test_guest_login_opens_over_home_from_menu_and_over_scan_from_qr(): void
    {
        $this->get('/participant/masuk')->assertInertia(fn ($page) => $page->component('participant/home')->where('modal', 'login')->has('prizes'));
        $this->get('/participant/daftar')->assertInertia(fn ($page) => $page->component('participant/home')->where('modal', 'register')->has('areas'));

        // Lewat scan QR warung: popup masuk tetap di atas halaman Scan.
        $this->get('/w07')->assertRedirect('/participant/masuk');
        $this->get('/participant/masuk')->assertInertia(fn ($page) => $page->component('participant/scan')->where('modal', 'login'));
        $this->post('/participant/scan', ['code' => 'W07'])->assertRedirect('/participant/masuk');
        $this->get('/participant/daftar')->assertInertia(fn ($page) => $page->component('participant/scan')->where('modal', 'register'));
    }

    public function test_login_without_scan_never_lands_on_the_board(): void
    {
        // Tamu membuka foto: popup masuk, bukan papan.
        $this->get('/participant/foto')->assertRedirect('/participant/masuk');

        // Masuk dari beranda tanpa scan QR dan belum pernah klaim: ke Scan, bukan papan.
        $this->readyParticipant();
        $this->post('/participant/keluar');
        $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '4826'])->assertRedirect('/participant/scan');
        $this->get('/participant/scan')->assertOk();
    }

    public function test_qr_address_opens_login_then_photo(): void
    {
        // Belum masuk: popup masuk, titik diingat di session.
        $this->get('/w07')->assertRedirect('/participant/masuk')->assertSessionHas('claim_outlet', 'W07');

        // Sudah masuk: langsung ke foto bungkus.
        $this->readyParticipant();
        $this->get('/w07')->assertRedirect('/participant/foto?outlet=W07');

        // Kembali ke halaman masuk/daftar setelah masuk: ke Scan tanpa popup supaya kamera tetap jalan.
        $this->get('/participant/masuk')->assertRedirect('/participant/scan');
        $this->get('/participant/daftar')->assertRedirect('/participant/scan');

        // QR tidak dikenal: kembali ke Scan dengan popup error, bukan halaman sendiri.
        $this->get('/x99')->assertRedirect('/participant/scan')->assertSessionHasErrors('qr');
        $this->assertDatabaseHas('rejects', ['reason' => 'unknown_qr']);
    }

    public function test_scan_resolves_known_outlet_and_rejects_unknown_code(): void
    {
        $this->post('/participant/scan', ['code' => 'w07'])
            ->assertRedirect('/participant/masuk');

        // QR tidak dikenal: kembali ke halaman scan dengan error untuk popup.
        $this->from('/participant/scan')->post('/participant/scan', ['code' => 'XX99'])
            ->assertRedirect('/participant/scan')->assertSessionHasErrors('qr');

        // QR asli berisi alamat titik (PRD FR-06).
        $this->post('/participant/scan', ['code' => 'https://pickme.example/w07'])
            ->assertRedirect('/participant/masuk');
        $this->from('/participant/scan')->post('/participant/scan', ['code' => 'https://toko-lain.example/promo'])
            ->assertRedirect('/participant/scan')->assertSessionHasErrors('qr');
    }

    public function test_guest_who_scanned_qr_goes_to_photo_after_register_and_consent(): void
    {
        $this->post('/participant/scan', ['code' => 'W07'])->assertRedirect('/participant/masuk');
        $this->post('/participant/daftar', $this->register())->assertRedirect('/participant/persetujuan');

        // QR sudah dipindai sebelum daftar: setelah setuju langsung ke foto, tidak scan ulang.
        $this->post('/participant/persetujuan', ['accepted' => true, 'truthful' => true])->assertRedirect('/participant/foto?outlet=W07');
    }

    public function test_non_student_cannot_start_a_claim(): void
    {
        $this->post('/participant/daftar', $this->register());
        $this->post('/participant/persetujuan', ['accepted' => true, 'truthful' => true]);
        $this->post('/participant/mahasiswa', ['is_student' => false]);

        $this->get('/participant/foto')->assertRedirect('/participant/mahasiswa/khusus');
        $this->assertDatabaseMissing('claims', ['participant_id' => Participant::first()->id]);
    }

    public function test_weak_pin_is_rejected(): void
    {
        $this->post('/participant/daftar', [...$this->register(), 'pin' => '1234', 'pin_confirmation' => '1234'])
            ->assertSessionHasErrors(['pin' => 'PIN harus 4 angka dan tidak boleh mudah ditebak.']);
        $this->assertDatabaseCount('participants', 0);
    }

    public function test_login_is_rate_limited_after_repeated_wrong_pins(): void
    {
        $this->post('/participant/daftar', $this->register());
        $this->post('/participant/keluar');

        foreach (range(1, config('participant.login_max_attempts')) as $i) {
            $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '9999'])
                ->assertSessionHasErrors(['pin' => 'Nomor atau PIN belum cocok. Lupa PIN? Hubungi admin.']);
        }

        // PIN benar pun ditahan sampai jeda habis.
        $response = $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '4826']);
        $this->assertStringContainsString('Terlalu banyak percobaan', session('errors')->first('pin'));
        $this->assertNull(session('participant_id'));
        $response->assertRedirect();
    }

    public function test_registration_is_limited_per_ip(): void
    {
        config(['participant.register_per_ip_per_day' => 2]);
        $this->post('/participant/daftar', $this->register(whatsapp: '081200000001'));
        $this->post('/participant/daftar', $this->register(whatsapp: '081200000002'));

        $this->post('/participant/daftar', $this->register(whatsapp: '081200000003'))->assertSessionHasErrors('whatsapp');
        $this->assertDatabaseCount('participants', 2);
    }

    public function test_registration_rejects_non_mobile_indonesian_number(): void
    {
        $this->post('/participant/daftar', $this->register(whatsapp: '080012345678'))->assertSessionHasErrors('whatsapp');
        $this->assertDatabaseCount('participants', 0);

        $this->post('/participant/daftar', $this->register(whatsapp: '081234567890'))->assertRedirect('/participant/persetujuan');
        $this->assertDatabaseCount('participants', 1);
    }

    public function test_registration_is_blocked_on_same_browser_or_device(): void
    {
        $first = [...$this->register(whatsapp: '081200000011'), 'device_id' => 'same-device'];
        $this->withCookie('pcid', 'browser-1')->post('/participant/daftar', $first)->assertRedirect('/participant/persetujuan');

        // Cookie yang sama tidak boleh dipakai untuk akun kedua.
        $this->withCookie('pcid', 'browser-1')->post('/participant/daftar', $this->register(whatsapp: '081200000012'))
            ->assertSessionHasErrors('whatsapp');

        // Cookie berbeda tapi perangkat sama juga ditolak.
        $third = [...$this->register(whatsapp: '081200000013'), 'device_id' => 'same-device'];
        $this->withCookie('pcid', 'browser-2')->post('/participant/daftar', $third)->assertSessionHasErrors('whatsapp');

        $this->assertDatabaseCount('participants', 1);
    }

    public function test_token_destination_must_be_entered_twice(): void
    {
        $participant = $this->readyParticipant();
        $claim = Claim::create(['participant_id' => $participant->id, 'outlet_id' => Outlet::first()->id, 'claim_code' => 'KLM0001', 'status' => 'approved']);
        $voucher = Voucher::create(['claim_id' => $claim->id, 'code' => 'KGRTOKEN1', 'type' => 'token', 'status' => 'pending_data']);

        $this->post("/participant/nomor-tujuan/{$voucher->id}", ['destination' => '12345678901', 'destination_confirmation' => '12345678900'])
            ->assertSessionHasErrors(['destination' => 'Kedua isian nomor belum sama.']);
        $this->post("/participant/nomor-tujuan/{$voucher->id}", ['destination' => '1234-5678-901', 'destination_confirmation' => '12345678901'])
            ->assertRedirect('/participant/terima-kasih');
        $this->assertSame('pending_process', $voucher->fresh()->status);
        $this->assertSame('12345678901', $voucher->fresh()->destination);

        // Setelah diproses, form tidak bisa dibuka lagi; setelah 3 kali ditolak: perlu bantuan admin.
        $this->get("/participant/nomor-tujuan/{$voucher->id}")->assertRedirect('/participant/hadiah');
        $voucher->update(['status' => 'rejected', 'failed_attempts' => 3]);
        $this->get("/participant/nomor-tujuan/{$voucher->id}")->assertRedirect('/participant/hadiah');
    }

    public function test_bensin_has_no_form_and_no_action(): void
    {
        $participant = $this->readyParticipant();
        $claim = Claim::create(['participant_id' => $participant->id, 'outlet_id' => Outlet::first()->id, 'claim_code' => 'KLM0002', 'status' => 'approved']);
        Voucher::create(['claim_id' => $claim->id, 'code' => 'KGRBENSIN', 'type' => 'bensin', 'status' => 'pending']);

        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page
            ->where('rewards.0.kind', 'bensin')
            ->where('rewards.0.status_label', 'Menunggu admin')
            ->where('rewards.0.action', null)
            ->where('rewards.0.href', null)
        );
    }

    public function test_goods_are_picked_up_at_the_outlet_without_address(): void
    {
        $participant = $this->readyParticipant();
        $outlet = Outlet::first();
        $claim = Claim::create(['participant_id' => $participant->id, 'outlet_id' => $outlet->id, 'claim_code' => 'KLM0003', 'status' => 'approved']);
        // Data lama yang masih menunggu alamat juga diarahkan ke warung, tanpa form alamat.
        $gift = Gift::create(['claim_id' => $claim->id, 'type' => 'merchandise', 'status' => 'pending_address']);

        $this->get("/participant/hadiah-barang/{$gift->id}")->assertInertia(fn ($page) => $page
            ->component('participant/hadiah-barang')
            ->where('gift.outlet', "{$outlet->code} · {$outlet->name}")
            ->where('reward.status_label', 'Ambil di warung')
            ->where('reward.description', "Ambil di warung tempat kamu klaim: {$outlet->name}")
            ->where('reward.follow_up', null)
            ->where('reward.href', route('participant.hadiah-barang', $gift->id)));
        $this->get("/participant/alamat/{$gift->id}")->assertNotFound();
    }

    public function test_mystery_gift_at_fifth_cap_gives_a_cms_prize(): void
    {
        config(['participant.mystery_voucher_chance' => 100, 'participant.daily_claim_limit' => 10]);
        $prize = MysteryPrize::create(['name' => 'Voucher Spotify', 'fulfillment' => 'kode', 'value' => 60000, 'stock' => 3]);
        $participant = $this->readyParticipant();
        $this->prizesAre('voucher');

        foreach (range(1, 5) as $i) {
            $this->uploadPhoto(seed: 10 + $i);
        }

        $this->assertSame(5, $participant->fresh()->caps);
        $voucher = Voucher::where('source', 'mystery')->firstOrFail();
        $this->assertSame('digital', $voucher->type);
        $this->assertSame('pending_process', $voucher->status);
        $this->assertSame(1, $prize->fresh()->given);
        // Mystery gift tampil paling atas di Hadiahku dengan nama dari CMS.
        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page
            ->where('rewards.0.mystery', true)
            ->where('rewards.0.title', 'Mystery gift: Voucher Spotify')
            ->where('rewards.0.status_label', 'Diproses admin')
            ->has('rewards', 6)
        );
        $this->get('/participant/mystery-gift')->assertInertia(fn ($page) => $page->where('reward.mystery', true));
        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page->where('mystery.mystery', true));

        // Admin mengisi kode: peserta melihat kodenya.
        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->post("/admin/mystery-gift/voucher/{$voucher->id}/kode", ['code' => 'SPTF-1234'])->assertSessionHas('mystery_wa');
        $this->get('/participant/mystery-gift')->assertInertia(fn ($page) => $page
            ->where('reward.code', 'SPTF-1234')->where('reward.status_label', 'Kode terkirim'));
    }

    public function test_free_pack_mystery_gift_waits_for_admin(): void
    {
        config(['participant.mystery_voucher_chance' => 100, 'participant.daily_claim_limit' => 10]);
        MysteryPrize::create(['name' => 'Produk gratis', 'fulfillment' => 'ambil', 'stock' => 5]);
        $participant = $this->readyParticipant();
        $this->prizesAre('voucher');

        foreach (range(1, 5) as $i) {
            $this->uploadPhoto(seed: 30 + $i);
        }

        $this->assertSame(5, $participant->fresh()->caps);
        // Pemberitahuan di layar hasil klaim cap ke-5.
        $this->get('/participant/klaim/berhasil')->assertInertia(fn ($page) => $page
            ->where('mystery.title', 'Mystery gift: Produk gratis')->where('hasMystery', true)
        );
        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page
            ->where('rewards.0.title', 'Mystery gift: Produk gratis')
            ->where('rewards.0.status_label', 'Menunggu admin')
        );
    }

    public function test_mystery_gift_respects_chance_stock_and_block_list(): void
    {
        config(['participant.daily_claim_limit' => 20]);
        $this->prizesAre('voucher');

        // Peluang 0%: tidak dapat, walau stok ada.
        config(['participant.mystery_voucher_chance' => 0]);
        MysteryPrize::create(['name' => 'Voucher Netflix', 'fulfillment' => 'kode', 'stock' => 5]);
        $first = $this->readyParticipant('081211110001');
        foreach (range(1, 5) as $i) {
            $this->uploadPhoto(seed: 50 + $i);
        }
        $this->assertSame(5, $first->fresh()->caps);
        $this->assertSame(0, Voucher::where('source', 'mystery')->count());
        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page->where('mystery', null));

        // Diblokir: tidak dapat walau peluang 100%.
        config(['participant.mystery_voucher_chance' => 100]);
        MysteryAccess::create(['whatsapp' => '081211110002', 'kind' => 'block']);
        $this->post('/participant/keluar');
        $this->readyParticipant('081211110002');
        foreach (range(1, 5) as $i) {
            $this->uploadPhoto(seed: 60 + $i);
        }
        $this->assertSame(0, Voucher::where('source', 'mystery')->count());

        // Stok habis: tidak dapat.
        MysteryPrize::query()->update(['given' => 5]);
        $this->post('/participant/keluar');
        $this->readyParticipant('081211110003');
        foreach (range(1, 5) as $i) {
            $this->uploadPhoto(seed: 70 + $i);
        }
        $this->assertSame(0, Voucher::where('source', 'mystery')->count());
    }

    public function test_limited_edition_slot_is_taken_at_board_and_counts_as_cap(): void
    {
        $participant = $this->readyParticipant();
        $this->prizesAre('limited');
        Slot::query()->update(['voucher_type_id' => null, 'voucher_code' => null]);

        $this->uploadPhoto(seed: 90);

        $this->assertSame(1, $participant->fresh()->caps);
        $gift = Gift::where('type', 'limited_edition')->firstOrFail();
        $this->assertSame('done', $gift->status);
        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page
            ->where('rewards.0.title', 'Limited edition')
            ->where('rewards.0.description', 'Ambil di warung tempat kamu klaim: '.Outlet::first()->name)
            ->where('rewards.0.status_label', 'Selesai'));
    }

    public function test_voucher_never_expires(): void
    {
        $participant = $this->readyParticipant();
        $claim = Claim::create(['participant_id' => $participant->id, 'outlet_id' => Outlet::first()->id, 'claim_code' => 'KLM0004', 'status' => 'approved']);
        // Voucher tidak punya masa berlaku: kolomnya sudah dihapus dan tidak pernah berstatus kadaluarsa.
        $this->assertFalse(Schema::hasColumn('vouchers', 'expires_at'));
        Voucher::create(['claim_id' => $claim->id, 'code' => 'KGROLD001', 'type' => 'voucher', 'status' => 'sent', 'created_at' => now()->subYear()]);

        $this->get('/participant/hadiah')->assertInertia(fn ($page) => $page->where('rewards.0.status_label', 'Terkirim'));
    }

    public function test_leaderboard_ranks_by_approved_claims_then_who_reached_first(): void
    {
        $outlet = Outlet::first();
        $area = Area::first()->id;
        $make = function (string $name, string $wa, array $times) use ($outlet, $area) {
            $p = Participant::create(['name' => $name, 'whatsapp' => $wa, 'birth_date' => '2000-01-01', 'area_id' => $area, 'pin_hash' => 'x', 'caps' => count($times)]);
            foreach ($times as $i => $time) {
                Claim::create(['participant_id' => $p->id, 'outlet_id' => $outlet->id, 'claim_code' => "KLM{$wa}{$i}", 'status' => 'approved', 'submitted_at' => $time, 'cap_at' => $time]);
            }
            // Klaim antre dan ditolak tidak dihitung.
            Claim::create(['participant_id' => $p->id, 'outlet_id' => $outlet->id, 'claim_code' => "KLM{$wa}X", 'status' => 'rejected', 'submitted_at' => now()]);

            return $p;
        };
        $make('Rani', '081100000001', [now()->subDays(20), now()->subHours(2)]);
        $make('Dimas', '081100000002', [now()->subDays(20), now()->subHours(5)]);
        $make('Bayu', '081100000003', [now()->subHour()]);

        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page
            ->component('participant/kartu')
            ->where('leaderboard.total.0.name', 'Dimas')
            ->where('leaderboard.total.0.caps', 2)
            ->where('leaderboard.total.0.prize', 'golden_slot')
            ->where('leaderboard.total.1.name', 'Rani')
            ->where('leaderboard.total.2.name', 'Bayu')
            ->has('leaderboard.weekly', 3)
            ->where('leaderboard.weekly.0.caps', 1)
            ->where('me', null)
        );

        $participant = $this->readyParticipant();
        $this->get('/participant/kartu')->assertInertia(fn ($page) => $page
            ->where('name', $participant->name)
            ->where('me.total', null)
        );
    }

    public function test_home_lists_prizes_from_active_board(): void
    {
        $this->get('/participant')->assertOk()->assertInertia(fn ($page) => $page
            ->component('participant/home')
            ->has('prizes', 4)
            ->where('prizes.0.type', 'voucher')
            ->where('prizes.0.value', 'Rp30.000')
            ->where('prizes.0.remaining', 9)
        );
    }

    public function test_support_pages_write_to_database(): void
    {
        $this->post('/participant/scan', ['code' => 'XX99']);
        $this->assertDatabaseHas('rejects', ['reason' => 'unknown_qr']);

        $this->post('/participant/lupa-pin', ['whatsapp' => '081234567890']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'pin_reset_requested']);

        $this->post('/participant/mahasiswa', ['is_student' => true])->assertRedirect('/participant/scan');
        $this->post('/participant/mahasiswa', ['is_student' => false])->assertRedirect('/participant/mahasiswa/khusus');
        $this->assertDatabaseHas('activity_logs', ['action' => 'student_confirmation']);
    }

    public function test_login_with_wrong_pin_is_rejected(): void
    {
        $this->post('/participant/daftar', $this->register());

        $this->post('/participant/masuk', ['whatsapp' => '081234567890', 'pin' => '9999'])
            ->assertSessionHasErrors('pin');
    }
}
