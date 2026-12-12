<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Board;
use App\Models\Claim;
use App\Models\ClaimPhoto;
use App\Models\DeviceEvent;
use App\Models\Gift;
use App\Models\MysteryPrize;
use App\Models\Outlet;
use App\Models\PackCode;
use App\Models\PackScan;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\PartnerPayout;
use App\Models\Setting;
use App\Models\Slot;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherType;
use App\Services\DeviceService;
use App\Services\PackCodeService;
use App\Services\RewardCreationService;
use App\Services\SlotPrizeService;
use App\Support\ActivityLogger;
use App\Support\ProgramParameters;
use App\Support\RewardPresenter;
use App\Support\Waktu;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CustomerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CustomerSeeder::class, AdminSeeder::class]);
        $this->admin = User::where('is_admin', true)->firstOrFail();
    }

    private function participant(string $wa = '081200000001'): Participant
    {
        return Participant::create(['name' => 'Tari', 'whatsapp' => $wa, 'birth_date' => '2000-01-01', 'area_id' => Area::first()->id, 'pin_hash' => 'x', 'is_student' => true]);
    }

    /** Klaim berhasil di slot kosong dengan jenis hadiah tertentu; hadiahnya langsung dibuat seperti alur peserta. */
    private function rewardedClaim(string $prize = 'voucher', ?Participant $participant = null, ?int $voucherTypeId = null): Claim
    {
        $slot = Slot::where('status', 'empty')->firstOrFail();
        $slot->update(['prize_type' => $prize, 'status' => 'used', 'used_at' => now()] + ($voucherTypeId ? ['voucher_type_id' => $voucherTypeId] : []));

        $claim = Claim::create([
            'participant_id' => ($participant ?? $this->participant())->id,
            'outlet_id' => Outlet::first()->id,
            'slot_id' => $slot->id,
            'code' => $slot->code,
            'claim_code' => 'KLM'.random_int(1000, 9999),
            'status' => 'approved',
            'submitted_at' => now(),
        ]);

        return app(RewardCreationService::class)->create($claim->fresh(['slot', 'participant']));
    }

    public function test_only_admins_can_open_the_panel(): void
    {
        $this->get('/admin')->assertRedirect('/login');

        $user = User::factory()->create(['is_admin' => false]);
        $this->actingAs($user)->get('/admin')->assertForbidden();

        $this->actingAs($this->admin)->get('/admin')->assertOk();
        $this->actingAs($this->admin)->get('/dashboard')->assertRedirect('/admin');
    }

    public function test_every_admin_page_renders(): void
    {
        // Ada data supaya semua query halaman ikut berjalan (peringkat, pemenuhan, kirim voucher, log).
        foreach (['voucher', 'token', 'bensin', 'merch'] as $i => $prize) {
            $claim = $this->rewardedClaim($prize, $this->participant('08120000010'.$i));
            $this->actingAs($this->admin);
        }

        $this->actingAs($this->admin);
        foreach (['/admin', '/admin/antrean-foto', '/admin/semua-klaim', '/admin/pemenuhan', '/admin/pemenuhan?tab=bensin', '/admin/pemenuhan?tab=barang',
            '/admin/kirim-voucher', '/admin/peringkat', '/admin/papan', '/admin/pembayaran',
            '/admin/master-data/warung', '/admin/master-data/area', '/admin/master-data/mitra', '/admin/master-data/jenis-voucher',
            '/admin/pengaturan', '/admin/log', '/admin/pengguna', '/admin/pengguna?tab=peserta'] as $url) {
            $this->get($url)->assertOk();
        }
        // Alamat lama diarahkan ke menu yang baru.
        $this->get('/admin/master-data')->assertInertia(fn ($page) => $page->component('admin/master-data')->has('counts')->has('stock'));
        foreach (['/admin/generator', '/admin/master-data/isi-papan', '/admin/pemenuhan?tab=bantuan'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/admin/mitra')->assertRedirect('/admin/pembayaran');
        $this->get('/admin/mitra?tab=akun')->assertRedirect('/admin/master-data/mitra');
    }

    public function test_outlet_account_belongs_to_one_warung_and_follows_its_area(): void
    {
        $this->actingAs($this->admin);
        $outlet = Outlet::first();

        $this->post('/admin/mitra', ['name' => 'Bu Warung', 'type' => 'outlet', 'whatsapp' => '081299990001'])->assertSessionHasErrors('outlet_id');
        $this->post('/admin/mitra', ['name' => 'Bu Warung', 'type' => 'outlet', 'outlet_id' => $outlet->id, 'whatsapp' => '081299990001'])->assertRedirect();
        $account = Partner::where('outlet_id', $outlet->id)->firstOrFail();
        $this->assertSame($outlet->area_id, $account->area_id);

        // Satu akun per warung.
        $this->post('/admin/mitra', ['name' => 'Lain', 'type' => 'outlet', 'outlet_id' => $outlet->id, 'whatsapp' => '081299990002'])->assertSessionHasErrors('outlet_id');

        // Area utama warung berubah: akunnya ikut.
        $other = Area::where('id', '!=', $outlet->area_id)->firstOrFail();
        $this->put("/admin/master-data/titik/{$outlet->id}", ['name' => $outlet->name, 'whatsapp' => '081299990010', 'area_ids' => [$other->id]])->assertRedirect();
        $this->assertSame($other->id, $account->fresh()->area_id);

        // Mitra voucher tidak punya area (PRD bagian 16).
        $this->post('/admin/mitra', ['name' => 'Kopi Tanpa Area', 'type' => 'umum', 'whatsapp' => '081299990003'])->assertSessionHasNoErrors();
    }

    public function test_token_success_needs_reference_and_third_failure_needs_admin(): void
    {
        $claim = $this->rewardedClaim('token');
        $this->actingAs($this->admin);
        $voucher = $claim->fresh()->voucher;
        $voucher->update(['status' => 'pending_process', 'destination' => '12345678901']);

        $this->post("/admin/pemenuhan/token/{$voucher->id}/berhasil", ['reference' => ''])->assertSessionHasErrors('reference');

        foreach ([1, 2, 3] as $attempt) {
            // Peserta mengisi ulang nomor tujuan.
            Voucher::whereKey($voucher->id)->update(['status' => 'pending_process']);
            $this->post("/admin/pemenuhan/token/{$voucher->id}/gagal", ['reason' => 'Nomor tidak terdaftar'])->assertRedirect();
        }
        $this->assertSame('needs_admin', $voucher->fresh()->status);
        $this->assertSame(3, $voucher->fresh()->failed_attempts);

        Voucher::whereKey($voucher->id)->update(['status' => 'pending_process']);
        $this->post("/admin/pemenuhan/token/{$voucher->id}/berhasil", ['reference' => 'REF-001'])->assertRedirect();
        $this->assertSame('sent', $voucher->fresh()->status);
        $this->assertSame('REF-001', $voucher->fresh()->reference);

        // Token yang sudah berhasil tidak hilang: pindah ke Riwayat dengan admin dan nomor referensinya.
        $this->get('/admin/pemenuhan?tab=token')->assertInertia(fn ($page) => $page
            ->where('view', 'antrean')->where('rows.token', fn ($rows) => collect($rows)->doesntContain('id', $voucher->id)));
        $this->get('/admin/pemenuhan?tab=token&lihat=riwayat')->assertInertia(fn ($page) => $page
            ->where('view', 'riwayat')
            ->where('historyCounts.token', 1)
            ->where('rows.token.0.id', $voucher->id)
            ->where('rows.token.0.label', 'Token terkirim')
            ->where('rows.token.0.processed.by', $this->admin->name)
            ->where('rows.token.0.processed.action', 'Menandai token berhasil')
            ->where('rows.token.0.processed.reference', 'REF-001'));
        // Item yang dibantu admin (nomor diperbaiki) tercatat di Riwayat tab Perlu bantuan.
        Voucher::whereKey($voucher->id)->update(['status' => 'needs_admin']);
        $this->post("/admin/pemenuhan/bantuan/{$voucher->id}", ['destination' => '98765432100'])->assertRedirect();
        $this->get('/admin/pemenuhan?tab=bantuan&lihat=riwayat')->assertInertia(fn ($page) => $page
            ->where('rows.bantuan.0.id', $voucher->id)
            ->where('rows.bantuan.0.processed.action', 'Memperbaiki nomor tujuan'));
        $csv = $this->get('/admin/pemenuhan/ekspor?lihat=riwayat')->streamedContent();
        $this->assertStringContainsString('Memperbaiki nomor tujuan', $csv);
        $this->assertStringContainsString($this->admin->name, $csv);
    }

    public function test_fuel_and_goods_fulfilment_flow(): void
    {
        $this->actingAs($this->admin);
        $fuelClaim = $this->rewardedClaim('bensin');
        $fuel = $fuelClaim->fresh()->voucher;

        $this->post("/admin/pemenuhan/bensin/{$fuel->id}/hubungi")->assertRedirect();
        $this->assertSame('contacted', $fuel->fresh()->status);
        $this->post("/admin/pemenuhan/bensin/{$fuel->id}/serahkan", ['date' => now()->toDateString(), 'recipient' => ''])->assertSessionHasErrors('recipient');
        $this->post("/admin/pemenuhan/bensin/{$fuel->id}/serahkan", ['date' => now()->toDateString(), 'recipient' => 'Tari'])->assertRedirect();
        $this->assertSame('handed_over', $fuel->fresh()->status);

        $goodsClaim = $this->rewardedClaim('merch', $this->participant('081200000002'));
        $gift = Gift::where('claim_id', $goodsClaim->id)->firstOrFail();
        $this->assertSame('done', $gift->status); // diambil di warung
        // Data lama yang menunggu alamat tetap bisa diproses admin.
        $gift->update(['status' => 'pending_address']);
        $this->post("/admin/pemenuhan/barang/{$gift->id}/kirim")->assertStatus(422); // belum ada alamat
        $gift->update(['status' => 'ready_to_ship', 'area' => 'Sukapura', 'address' => 'Jl. Contoh 1']);
        $this->post("/admin/pemenuhan/barang/{$gift->id}/kirim")->assertRedirect();
        $this->post("/admin/pemenuhan/barang/{$gift->id}/selesai")->assertRedirect();

        // Bensin yang sudah diserahkan dan barang yang sudah diterima pindah dari antrean ke Riwayat.
        $this->get('/admin/pemenuhan?tab=bensin')->assertInertia(fn ($page) => $page->where('rows.bensin', []));
        $this->get('/admin/pemenuhan?tab=bensin&lihat=riwayat')->assertInertia(fn ($page) => $page
            ->where('rows.bensin.0.id', $fuel->id)->where('rows.bensin.0.processed.action', 'Mencatat serah terima'));
        $this->get('/admin/pemenuhan?tab=barang')->assertInertia(fn ($page) => $page->where('rows.barang', []));
        $this->get('/admin/pemenuhan?tab=barang&lihat=riwayat')->assertInertia(fn ($page) => $page
            ->where('rows.barang.0.id', $gift->id)->where('rows.barang.0.processed.action', 'Menandai selesai diterima'));
        $this->assertSame('done', $gift->fresh()->status);
        $this->assertNotNull($gift->fresh()->shipped_at);
    }

    public function test_voucher_dispatch_marks_sent(): void
    {
        // Voucher mitra (bukan pulsa/kuota, yang menunggu nomor HP dan tidak dikirim lewat layar ini).
        $claim = $this->rewardedClaim('voucher', voucherTypeId: VoucherType::where('fulfillment', 'mitra')->value('id'));
        $this->actingAs($this->admin);
        $voucher = $claim->fresh()->voucher;

        $this->get('/admin/kirim-voucher')->assertInertia(fn ($page) => $page->where('rows.0.code', $voucher->code));

        // Teks pesan WhatsApp diatur di Pengaturan; penanda {kode} dan {nama} diganti data peserta.
        $this->post('/admin/pengaturan/pesan-wa', ['templates' => ['voucher_dispatch' => 'Hai {nama}, kode kamu {kode} ya']])->assertSessionHasNoErrors();
        $this->get('/admin/pengaturan')->assertInertia(fn ($page) => $page->where('waTemplates', fn ($t) => collect($t)->firstWhere('key', 'voucher_dispatch')['text'] === 'Hai {nama}, kode kamu {kode} ya'));
        $this->get('/admin/kirim-voucher')->assertInertia(fn ($page) => $page->where('rows.0.wa', fn ($url) => str_contains(urldecode($url), "kode kamu {$voucher->code} ya")));
        // Dikosongkan: kembali ke teks bawaan.
        $this->post('/admin/pengaturan/pesan-wa', ['templates' => ['voucher_dispatch' => '']]);
        $this->get('/admin/kirim-voucher')->assertInertia(fn ($page) => $page->where('rows.0.wa', fn ($url) => str_contains(urldecode($url), "Kode voucher: {$voucher->code}")));

        $this->post("/admin/kirim-voucher/{$voucher->id}/terkirim")->assertRedirect();
        $this->assertNotNull($voucher->fresh()->sent_at);

        // Yang sudah dikirim tetap tampil di daftar, dengan status terkirim.
        $this->get('/admin/kirim-voucher')->assertInertia(fn ($page) => $page
            ->where('rows.0.code', $voucher->code)
            ->whereNot('rows.0.sent_at', null)
            ->where('counts.sudah', 1));
        $this->get('/admin/kirim-voucher?tab=perlu')->assertInertia(fn ($page) => $page->where('rows', []));
    }

    public function test_emergency_pause_needs_reason_and_confirmation_and_blocks_claims(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/darurat/jeda', ['scope' => 'program', 'reason' => 'Uji', 'confirm' => true])->assertSessionHasErrors('reason');
        $this->post('/admin/darurat/jeda', ['scope' => 'program', 'reason' => 'Gangguan sistem', 'confirm' => false])->assertSessionHasErrors('confirm');
        $this->post('/admin/darurat/jeda', ['scope' => 'program', 'reason' => 'Gangguan sistem', 'confirm' => true])->assertRedirect();
        $this->assertTrue(Setting::programPaused());
        $this->assertFalse(Outlet::first()->isActive());

        $this->post('/admin/darurat/lanjutkan', ['scope' => 'program'])->assertRedirect();
        $this->assertFalse(Setting::programPaused());

        $outlet = Outlet::first();
        $this->post('/admin/darurat/jeda', ['scope' => 'outlet', 'outlet_id' => $outlet->id, 'reason' => 'Papan rusak', 'confirm' => true]);
        $this->assertFalse($outlet->fresh()->isActive());
        $this->assertSame(1, ActivityLog::where('action', 'outlet.paused')->count());
    }

    public function test_settings_update_overrides_config_and_is_logged(): void
    {
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk();
        $values = collect(ProgramParameters::editable())->mapWithKeys(fn ($m, $k) => [str_replace('.', '__', $k) => (int) config($k)])->all();
        $values['participant__flags__late_code_minutes'] = 45;
        $values['participant__daily_claim_limit'] = 5;
        $values['participant__voucher_expiry_days'] = 7;

        $this->post('/admin/pengaturan', ['values' => $values])->assertRedirect();
        $this->assertSame('45', Setting::get('param.participant.flags.late_code_minutes'));
        $this->assertSame('5', Setting::get('param.participant.daily_claim_limit'));
        $this->assertSame('7', Setting::get('param.participant.voucher_expiry_days'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.updated']);

        // Nilai tersimpan diterapkan saat aplikasi berjalan.
        config(['participant.flags.late_code_minutes' => 30]);
        ProgramParameters::apply();
        $this->assertSame(45, config('participant.flags.late_code_minutes'));
    }

    public function test_partner_pin_reset_payout_and_correction(): void
    {
        $this->actingAs($this->admin);
        Storage::fake('local');
        $this->post('/admin/mitra', ['name' => 'Kopi Baru', 'type' => 'umum', 'area_id' => Area::first()->id, 'whatsapp' => '081299990000'])
            ->assertSessionHas('partner_pin');
        $partner = Partner::where('name', 'Kopi Baru')->firstOrFail();
        $this->assertNotNull($partner->pin_hash);

        $this->post("/admin/mitra/{$partner->id}/koreksi", ['count' => 3, 'reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/admin/mitra/{$partner->id}/koreksi", ['count' => 3, 'reason' => 'Struk mitra lebih banyak'])->assertRedirect();
        // Bukti transfer wajib berupa file (foto atau PDF).
        $this->post("/admin/mitra/{$partner->id}/dibayar", ['paid_at' => now()->toDateString()])->assertSessionHasErrors('proof_file');
        $this->post("/admin/mitra/{$partner->id}/dibayar", [
            'paid_at' => now()->toDateString(),
            'proof_file' => UploadedFile::fake()->create('transfer.pdf', 120, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $payout = PartnerPayout::where('partner_id', $partner->id)->firstOrFail();
        Storage::disk('local')->assertExists($payout->proof_path);
        $this->get("/admin/mitra/bukti-bayar/{$payout->id}")->assertOk();
        $this->get('/admin/pembayaran/ekspor')->assertOk();
        $this->post("/admin/mitra/{$partner->id}/koreksi", ['count' => 4, 'reason' => 'Coba ubah setelah dibayar'])->assertStatus(422);
    }

    public function test_vouchers_follow_master_data_voucher_types(): void
    {
        // Seeder mengisi semua slot voucher/token/bensin dengan jenis voucher dari master data (merch dan limited tanpa jenis).
        $this->assertSame(0, Slot::whereNull('voucher_type_id')->whereIn('prize_type', ['voucher', 'token', 'bensin'])->count());

        $kopi = VoucherType::where('name', 'Kopi')->firstOrFail();
        $claim = $this->rewardedClaim('voucher', null, $kopi->id);
        $this->actingAs($this->admin);

        $voucher = $claim->fresh()->voucher;
        $this->assertSame($kopi->id, $voucher->voucher_type_id);
        $this->assertSame(30000, $voucher->value);
        $this->assertSame($kopi->partner_id, $voucher->partner_id);
        $reward = RewardPresenter::voucher($voucher);
        $this->assertSame('Voucher Kopi', $reward['title']);
        $this->assertStringContainsString('Kopi Groei', $reward['description']);

        // Jenis yang tidak cocok dengan hadiah slot diganti jenis yang cocok.
        $token = $this->rewardedClaim('token', $this->participant('081200000077'), $kopi->id);
        $this->assertSame('agregator', $token->fresh()->voucher->voucherType->fulfillment);
    }

    public function test_board_print_sheet_lists_slot_codes_and_contents(): void
    {
        $outlet = Outlet::first();
        $this->actingAs($this->admin)->get("/admin/papan/{$outlet->code}/cetak")->assertInertia(fn ($page) => $page
            ->component('admin/cetak-papan')
            ->where('outlet.qr', url($outlet->code))
            ->has('slots', 25)
            ->where('slots.0.code', $outlet->board->slots()->where('position', 'A1')->value('code')));
        $this->assertDatabaseHas('activity_logs', ['action' => 'board.printed', 'actor_type' => 'admin']);
    }

    public function test_new_outlet_gets_qr_address_and_25_slots(): void
    {
        [$first, $second] = Area::orderBy('id')->take(2)->get();
        $this->actingAs($this->admin)->post('/admin/master-data/titik', ['code' => 'w21', 'name' => 'Warung Baru'])->assertSessionHasErrors('area_ids');
        $this->post('/admin/master-data/titik', ['code' => 'w21', 'name' => 'Warung Baru', 'area_ids' => [$first->id, $second->id]])->assertSessionHasErrors('whatsapp');
        $this->post('/admin/master-data/titik', ['code' => 'w21', 'name' => 'Warung Baru', 'whatsapp' => '081299990011', 'area_ids' => [$first->id, $second->id]])->assertRedirect();
        $outlet = Outlet::where('code', 'W21')->firstOrFail();
        $this->assertSame('081299990011', $outlet->whatsapp);
        // Satu warung mencakup banyak area kos; area pertama jadi area utama.
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $outlet->areas()->pluck('areas.id')->all());
        $this->assertSame($first->id, $outlet->area_id);
        // Generator sudah terkunci: papan warung baru langsung terisi dari sisa stok.
        $this->assertSame(25, $outlet->board->slots()->count());
        $this->post('/admin/generator/isi')->assertSessionHasNoErrors();
        $this->assertSame(25, $outlet->board->slots()->count());
        $this->assertSame(0, $outlet->board->slots()->whereNull('voucher_type_id')->whereIn('prize_type', ['voucher', 'token', 'bensin'])->count());
        // Admin yang men-scan dianggap uji QR; peserta (tanpa login admin) diarahkan masuk.
        auth()->logout();
        $this->get('/w21')->assertRedirect('/participant/masuk');
    }

    public function test_log_export_is_csv(): void
    {
        $this->actingAs($this->admin)->post('/admin/peringkat/tutup', ['confirm' => true])->assertRedirect();
        $response = $this->get('/admin/log/ekspor');
        $response->assertOk();
        $this->assertStringContainsString('Menutup peringkat', $response->streamedContent());
    }

    public function test_roles_limit_changes_exports_and_admin_accounts(): void
    {
        $viewer = User::factory()->create(['is_admin' => true, 'role' => 'viewer']);
        $operator = User::factory()->create(['is_admin' => true, 'role' => 'operator']);

        // Viewer: boleh membuka halaman, tombol aksi disembunyikan, tidak boleh mengubah atau mengekspor.
        $this->actingAs($viewer)->get('/admin/semua-klaim')->assertOk()->assertInertia(fn ($page) => $page->where('admin.canManage', false));
        $this->post('/admin/peringkat/tutup', ['confirm' => true])->assertForbidden();
        $this->get('/admin/semua-klaim/ekspor')->assertForbidden();

        // Operator: export tercatat di log, tapi tidak bisa mengubah akun admin lain.
        $this->actingAs($operator)->get('/admin/pemenuhan/ekspor?dari=2026-01-01')->assertOk();
        $this->assertTrue(ActivityLog::where('action', 'data.exported')->where('actor_id', $operator->id)->exists());
        $this->put("/admin/pengguna/admin/{$this->admin->id}", ['name' => 'x', 'email' => 'x@x.id', 'password' => 'takeover123'])->assertForbidden();

        // Nomor WA tampil lengkap untuk operator (halaman dan export), tersamar untuk viewer.
        $this->participant('081234567890');
        $this->assertStringContainsString('081234567890', $this->get('/admin/pengguna/ekspor')->streamedContent());
        $this->get('/admin/pengguna?tab=peserta')->assertInertia(fn ($page) => $page->where('participants', fn ($rows) => collect($rows)->contains('whatsapp', '081234567890')));
        $this->actingAs($viewer)->get('/admin/pengguna?tab=peserta')->assertInertia(fn ($page) => $page
            ->where('participants', fn ($rows) => collect($rows)->contains('whatsapp', '0812••••7890') && ! collect($rows)->contains('whatsapp', '081234567890')));
        $this->actingAs($this->admin);
        $this->get('/admin/semua-klaim/ekspor?warung=1')->assertOk();

        // Super admin tidak bisa menurunkan perannya sendiri.
        $this->put("/admin/pengguna/admin/{$this->admin->id}", ['name' => 'A', 'email' => $this->admin->email, 'password' => null, 'role' => 'viewer']);
        $this->assertSame('super_admin', $this->admin->fresh()->role);
    }

    public function test_archive_stops_claims_and_partner_login_and_used_prizes_stay(): void
    {
        $this->actingAs($this->admin);
        $outlet = Outlet::where('code', 'W07')->firstOrFail();
        $this->assertTrue($outlet->isActive());
        $this->put("/admin/master-data/titik/{$outlet->id}/arsip")->assertRedirect();
        $this->assertFalse($outlet->fresh()->isActive());

        // Warung terarsip tidak ikut angka program berjalan.
        $live = Outlet::whereNull('archived_at')->count();
        $this->get('/admin')->assertInertia(fn ($page) => $page
            ->where('topOutlets', fn ($rows) => collect($rows)->doesntContain('code', 'W07'))
            ->where('admin.outlets', fn ($rows) => count($rows) === $live && collect($rows)->doesntContain('code', 'W07')));
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('checks.outlets', $live));

        $partner = Partner::create(['name' => 'Arsip', 'type' => 'umum', 'pin_hash' => Hash::make('7531'), 'status' => 'active']);
        $this->put("/admin/master-data/mitra/{$partner->id}/arsip")->assertRedirect();
        $this->post('/mitra/masuk', ['pin' => '7531'])->assertSessionHasErrors('pin');

        $prize = MysteryPrize::create(['name' => 'Kuota', 'fulfillment' => 'topup', 'value' => 10000, 'stock' => 5, 'given' => 1, 'active' => true]);
        $this->delete("/admin/mystery-gift/hadiah/{$prize->id}")->assertSessionHasErrors('prize');
        $this->assertModelExists($prize);
    }

    public function test_data_tables_sort_filter_and_export_what_is_shown(): void
    {
        $this->actingAs($this->admin);
        $a = $this->participant('081200000011');
        $a->update(['name' => 'Ani']);
        $b = $this->participant('081200000012');
        $b->update(['name' => 'Budi', 'blocked_at' => now(), 'blocked_reason' => 'Uji', 'is_student' => false]);
        $first = $this->rewardedClaim('voucher', $a, VoucherType::where('fulfillment', 'mitra')->value('id'));
        $second = $this->rewardedClaim('voucher', $b);

        // Semua klaim: urut per kolom (server), dan export mengikuti urutan yang sama.
        $codes = fn ($dir) => collect($this->get("/admin/semua-klaim?sort=participant&dir={$dir}")->viewData('page')['props']['claims']['data'])->pluck('participant')->all();
        $this->assertSame(['Ani', 'Budi'], $codes('asc'));
        $this->assertSame(['Budi', 'Ani'], $codes('desc'));
        $csv = $this->get('/admin/semua-klaim/ekspor?sort=participant&dir=desc')->streamedContent();
        $this->assertTrue(strpos($csv, 'Budi') < strpos($csv, 'Ani'));

        // Peserta: filter status/mahasiswa dan export sesuai filter.
        $this->get('/admin/pengguna?tab=peserta&status=diblokir')->assertInertia(fn ($page) => $page
            ->where('participants', fn ($rows) => collect($rows)->pluck('name')->all() === ['Budi'])
            ->where('filters.status', 'diblokir'));
        $this->get('/admin/pengguna?tab=peserta&mahasiswa=ya&sort=name&dir=asc')->assertInertia(fn ($page) => $page
            ->where('participants.0.name', 'Ani')->where('participants', fn ($rows) => collect($rows)->doesntContain('name', 'Budi')));
        $csv = $this->get('/admin/pengguna/ekspor?status=diblokir')->streamedContent();
        $this->assertStringContainsString('Budi', $csv);
        $this->assertStringNotContainsString('Ani', $csv);

        // Warung: export mengikuti filter status dan akun.
        $paused = Outlet::where('code', 'W07')->firstOrFail();
        $paused->update(['status' => 'paused']);
        $csv = $this->get('/admin/master-data/warung/ekspor?status=dijeda')->streamedContent();
        $this->assertCount(2, preg_split('/\R/', trim($csv)), 'judul + satu warung dijeda');
        $this->assertStringContainsString('W07', $csv);

        // Mitra: export per tab (akun warung vs mitra).
        Partner::create(['name' => 'Akun W07', 'type' => 'outlet', 'outlet_id' => $paused->id, 'status' => 'active']);
        $csv = $this->get('/admin/master-data/mitra/ekspor?jenis=warung')->streamedContent();
        $this->assertStringContainsString('Akun W07', $csv);
        $this->assertStringNotContainsString(',umum,', $csv);

        // Export Warung mengikuti urutan kolom yang dipilih di tabel.
        $codes = fn ($csv) => collect(preg_split('/\R/', trim($csv)))->skip(1)->map(fn ($line) => str_getcsv($line)[1])->values()->all();
        $asc = $codes($this->get('/admin/master-data/warung/ekspor?sort=code&dir=asc')->streamedContent());
        $desc = $codes($this->get('/admin/master-data/warung/ekspor?sort=code&dir=desc')->streamedContent());
        $this->assertSame(array_reverse($asc), $desc);

        // Kirim voucher: export ikut tab; opsi semua jenis tetap tersedia terpisah.
        $first->voucher->update(['status' => 'sent', 'sent_at' => null]);
        $this->assertStringContainsString($first->voucher->code, $this->get('/admin/kirim-voucher/ekspor?tab=perlu')->streamedContent());
        $this->assertStringNotContainsString($first->voucher->code, $this->get('/admin/kirim-voucher/ekspor?tab=sudah')->streamedContent());
        $this->assertStringContainsString($first->voucher->code, $this->get('/admin/kirim-voucher/ekspor?semua_jenis=1')->streamedContent());

        // Log: export ikut kata pencarian.
        $log = $this->get('/admin/log/ekspor?q=Mengekspor')->streamedContent();
        $this->assertStringContainsString('Mengekspor data', $log);
        $this->assertStringNotContainsString('Menutup peringkat', $log);

        // Tautan antar data: ID peserta dan klaim tersedia di halaman lain.
        $this->get('/admin/antrean-foto')->assertOk();
        $this->get('/admin/kirim-voucher')->assertInertia(fn ($page) => $page
            ->where('rows', fn ($rows) => collect($rows)->contains(fn ($r) => $r['claim_id'] === $first->id && $r['participant_id'] === $a->id)));
        $this->get('/admin/papan/'.$first->outlet->code)->assertInertia(fn ($page) => $page
            ->where('selected.slots', fn ($slots) => collect($slots)->contains(fn ($x) => $x['claim_id'] === $first->id && $x['participant_id'] === $a->id)));
    }

    public function test_partner_payment_page_shows_every_week(): void
    {
        $this->actingAs($this->admin);
        $partner = Partner::create(['name' => 'Kopi Mingguan', 'type' => 'umum', 'status' => 'active']);
        foreach ([0, 2] as $weeksAgo) {
            $claim = $this->rewardedClaim('voucher', $this->participant('08120000003'.$weeksAgo));
            $claim->voucher->update(['partner_id' => $partner->id, 'status' => 'redeemed', 'redeemed_at' => now()->subWeeks($weeksAgo), 'value' => 30000]);
        }

        $this->get("/admin/pembayaran?mitra={$partner->id}")->assertInertia(fn ($page) => $page
            ->where('detail.history', fn ($weeks) => count($weeks) === 2
                && $weeks[0]['week'] === now()->startOfWeek()->toDateString()
                && $weeks[1]['week'] === now()->subWeeks(2)->startOfWeek()->toDateString()
                && $weeks[0]['count'] === 1 && $weeks[0]['value'] === 30000 && $weeks[0]['status'] === 'menunggu_bayar'));
    }

    public function test_shared_device_rules_and_admin_views(): void
    {
        $this->actingAs($this->admin);
        $a = $this->participant('081200000051');
        $b = $this->participant('081200000052');
        $c = $this->participant('081200000053');
        $d = $this->participant('081200000054');
        $event = fn (Participant $p, string $device, ?string $fp, string $ip) => DeviceEvent::create([
            'participant_id' => $p->id, 'device_id' => $device, 'browser_fp' => $fp, 'event_type' => 'login', 'ip' => $ip, 'occurred_at' => now(),
        ]);
        // A dan B: ID perangkat berbeda (mis. mode penyamaran), sidik jari browser dan jaringan sama -> yakin.
        $event($a, 'dev-a', 'fp1111aaaa', '10.0.0.1');
        $event($b, 'dev-b', 'fp1111aaaa', '10.0.0.1');
        // C: sidik jari sama tapi jaringan lain -> hanya mirip (bisa HP model sama), tidak dianggap perangkat ganda.
        $event($c, 'dev-c', 'fp1111aaaa', '10.9.9.9');
        // D: perangkat sendiri.
        $event($d, 'dev-d', 'fp2222bbbb', '10.0.0.1');
        // ID perangkat "unknown-device" tidak pernah dianggap sama.
        $event($c, 'unknown-device', null, '10.5.5.5');
        $event($d, 'unknown-device', null, '10.5.5.5');

        $devices = app(DeviceService::class);
        $this->assertTrue($devices->sharesDevice($a));
        $this->assertTrue($devices->sharesDevice($b));
        $this->assertFalse($devices->sharesDevice($c));
        $this->assertFalse($devices->sharesDevice($d));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], DeviceService::sharedParticipantIds()->pluck('participant_id')->unique()->values()->all());

        // Daftar peserta: lencana dan filter "perangkat ganda" memakai aturan yang sama.
        $this->get('/admin/pengguna?tab=peserta&perangkat=ganda')->assertInertia(fn ($page) => $page
            ->where('participants', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === collect([$a->id, $b->id])->sort()->values()->all()
                && collect($rows)->every(fn ($r) => $r['shared_device'] === true)));

        // Detail A: B yakin (dengan alasan), C mirip.
        $this->get("/admin/pengguna/peserta/{$a->id}")->assertInertia(fn ($page) => $page
            ->where('peserta.shared_device', true)
            ->where('devices.linked', fn ($rows) => collect($rows)->firstWhere('id', $b->id)['level'] === 'yakin'
                && collect($rows)->firstWhere('id', $b->id)['reasons'] === ['Sidik jari browser dan jaringan sama']
                && collect($rows)->firstWhere('id', $c->id)['level'] === 'mirip'));
        $this->get("/admin/pengguna/peserta/{$d->id}")->assertInertia(fn ($page) => $page->where('devices.linked', [])->where('peserta.shared_device', false));

        // Export ikut filter dan berisi kolom Perangkat ganda.
        $csv = $this->get('/admin/pengguna/ekspor?perangkat=ganda')->streamedContent();
        $this->assertStringContainsString('Perangkat ganda', $csv);
        $this->assertStringContainsString('081200000051', $csv);
        $this->assertStringNotContainsString('081200000053', $csv);
    }

    public function test_admin_turns_off_pack_qr_requirement_per_warung(): void
    {
        $this->actingAs($this->admin);
        $w07 = Outlet::where('code', 'W07')->firstOrFail();
        $this->post('/admin/qr-bungkus', ['outlet_id' => $w07->id, 'count' => 2]);
        $before = PackCode::orderBy('id')->pluck('status', 'code')->all();

        // Saklar hanya disimpan di pengaturan: data QR tidak berubah.
        $this->post("/admin/qr-bungkus/warung/{$w07->id}/wajib")->assertSessionHas('status');
        $this->assertFalse(PackCodeService::requiredAt($w07));
        $this->assertSame($before, PackCode::orderBy('id')->pluck('status', 'code')->all());
        $this->get('/admin/qr-bungkus')->assertInertia(fn ($page) => $page
            ->where('outlets', fn ($rows) => collect($rows)->firstWhere('id', $w07->id)['qr_required'] === false
                && collect($rows)->where('id', '!=', $w07->id)->every(fn ($row) => $row['qr_required'])));
        $this->assertTrue(ActivityLog::where('action', 'pack.required_toggled')->exists());

        $this->post("/admin/qr-bungkus/warung/{$w07->id}/wajib");
        $this->assertTrue(PackCodeService::requiredAt($w07));
    }

    public function test_super_admin_sets_open_and_edit_access_per_admin_account(): void
    {
        $this->actingAs($this->admin);
        $access = ['open' => ['semua-klaim', 'pemenuhan', 'md-area', 'log'], 'edit' => ['pemenuhan'], 'export' => false, 'wa' => false];
        $this->post('/admin/pengguna/admin', [
            'name' => 'Tim klien', 'email' => 'klien@pickme.test', 'password' => 'rahasia123', 'role' => 'operator', 'access' => $access,
        ])->assertSessionHasNoErrors();
        $client = User::where('email', 'klien@pickme.test')->firstOrFail();
        $this->assertSame('operator', $client->role);
        $this->post('/admin/pengguna/admin', ['name' => 'X', 'email' => 'x@pickme.test', 'password' => 'rahasia123', 'access' => ['open' => ['bukan-menu']]])
            ->assertSessionHasErrors('access.open.0');
        $this->get('/admin/pengguna?tab=admin')->assertInertia(fn ($page) => $page
            ->where('admins', fn ($admins) => collect($admins)->firstWhere('email', 'klien@pickme.test')['access']['edit'] === ['pemenuhan'])
            ->has('menus.0.edit'));

        $this->actingAs($client);
        // Tidak dibuka: halaman dan aksinya ditolak.
        $this->get('/admin/pengaturan')->assertForbidden();
        $this->post('/admin/darurat/jeda', ['reason' => 'x'])->assertForbidden();
        $this->get('/admin/generator')->assertForbidden();
        // Dibuka tanpa Ubah: bisa dilihat, aksinya ditolak.
        $this->get('/admin/master-data/area')->assertOk();
        $this->post('/admin/master-data/area', ['name' => 'Baru'])->assertForbidden();
        $this->get('/admin/log')->assertOk();
        // Dibuka dengan Ubah: aksi lolos ke controller (bukan 403 izin).
        $this->post('/admin/pemenuhan/barang/999999/selesai')->assertNotFound();
        // Export dan nomor WA lengkap mengikuti centang.
        $this->assertFalse($client->canExport());
        $this->assertFalse($client->canViewFullWhatsapp());
        $this->get('/admin/semua-klaim/ekspor')->assertForbidden();
        $this->get('/admin')->assertOk()->assertInertia(fn ($page) => $page->where('admin.access.open', $access['open'])->where('admin.access.export', false));

        // Akun lama tanpa catatan izin tetap penuh; viewer lama tetap hanya melihat.
        $old = User::factory()->create(['is_admin' => true, 'role' => 'operator']);
        $this->assertTrue($old->canExport());
        $this->actingAs($old)->get('/admin/pengaturan')->assertOk();
        $viewer = User::factory()->create(['is_admin' => true, 'role' => 'viewer']);
        $this->actingAs($viewer)->post('/admin/master-data/area', ['name' => 'Baru'])->assertForbidden();
        $this->assertFalse($viewer->canExport());

        // Super admin selalu penuh.
        $this->actingAs($this->admin)->get('/admin/pengaturan')->assertOk();
        $this->assertTrue($this->admin->canExport());
    }

    public function test_admin_manages_pack_qr_per_warung(): void
    {
        $this->actingAs($this->admin);
        $w07 = Outlet::where('code', 'W07')->firstOrFail();
        $this->post('/admin/qr-bungkus', ['outlet_id' => $w07->id, 'count' => 5])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(5, PackCode::where('outlet_id', $w07->id)->count());
        $this->assertTrue(ActivityLog::where('action', 'pack.generated')->exists());
        $this->post('/admin/qr-bungkus', ['outlet_id' => $w07->id, 'count' => 0])->assertSessionHasErrors('count');

        $used = PackCode::first();
        $used->update(['status' => 'used', 'used_at' => now()]);
        PackScan::create(['code' => $used->code, 'result' => 'used', 'outlet_id' => $w07->id]);

        $this->get('/admin/qr-bungkus?status=unused')->assertInertia(fn ($page) => $page
            ->component('admin/qr-bungkus')
            ->where('summary.total', 5)->where('summary.used', 1)->where('summary.failed', 1)
            ->where('pagination.total', 4)
            ->where('outlets', fn ($rows) => collect($rows)->firstWhere('code', 'W07')['used'] === 1));
        $csv = $this->get("/admin/qr-bungkus/ekspor?warung={$w07->id}&status=used")->streamedContent();
        $this->assertStringContainsString($used->code, $csv);
        $this->assertCount(2, preg_split('/\R/', trim($csv)));
        // Unduh QR sisa: daftar kode yang belum dipindai (gambar dan ZIP dibuat di browser), tercatat sebagai export.
        $one = $this->getJson("/admin/qr-bungkus/unduh?warung={$w07->id}")->assertOk()->json('outlets');
        $this->assertSame(['W07'], array_column($one, 'code'));
        $this->assertCount(4, $one[0]['codes']);
        $this->assertNotContains($used->code, array_column($one[0]['codes'], 'code'));
        // Nomor urut tetap per warung: QR no. 1 sudah dipakai, jadi unduhan mulai dari no. 2.
        $this->assertSame([2, 3, 4, 5], array_column($one[0]['codes'], 'no'));
        $all = $this->getJson('/admin/qr-bungkus/unduh')->assertOk()->json('outlets');
        $this->assertSame(4, array_sum(array_map(fn ($o) => count($o['codes']), $all)));
        $this->assertTrue(ActivityLog::where('action', 'data.exported')->where('metadata', 'like', '%qr-bungkus-W07%')->exists());
        $this->get('/admin')->assertInertia(fn ($page) => $page->where('stats.packUsed', 1)->where('stats.packTotal', 5)->where('stats.packFailed', 1));

        // Viewer hanya melihat; tidak bisa membuat atau mengekspor.
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => 'viewer']));
        $this->get('/admin/qr-bungkus')->assertOk();
        $this->post('/admin/qr-bungkus', ['outlet_id' => $w07->id, 'count' => 5])->assertForbidden();
        $this->get('/admin/qr-bungkus/ekspor')->assertForbidden();
        $this->getJson("/admin/qr-bungkus/unduh?warung={$w07->id}")->assertForbidden();
    }

    public function test_admin_fixes_wrong_pack_qr_input(): void
    {
        $this->actingAs($this->admin);
        $w07 = Outlet::where('code', 'W07')->firstOrFail();
        $w02 = Outlet::firstOrCreate(['code' => 'W02'], ['name' => 'Warung Dua', 'area_id' => Area::first()->id, 'status' => 'active']);
        $packs = app(PackCodeService::class);
        $batch = $packs->generate($w07, 4, 'salah-W07');
        [$a, $b, $c, $d] = PackCode::where('batch', $batch)->orderBy('id')->get()->all();
        $c->update(['status' => 'reserved', 'participant_id' => $this->participant()->id]);
        $d->update(['status' => 'used']);
        PackScan::create(['code' => $c->code, 'result' => 'ok', 'outlet_id' => $w07->id]);

        // Detail: gambar/kode, status, riwayat pemindaian, dan boleh diubah hanya bila belum dipindai.
        $this->get("/admin/qr-bungkus/{$c->id}")->assertInertia(fn ($page) => $page
            ->component('admin/qr-bungkus-detail')->where('pack.code', $c->code)->where('pack.editable', false)->where('scans.0.ok', true));
        $this->get("/admin/qr-bungkus/{$a->id}")->assertInertia(fn ($page) => $page->where('pack.editable', true));

        // Satu kode: pindah warung dan hapus; QR yang sudah dipindai/dipakai ditolak.
        $this->put("/admin/qr-bungkus/{$a->id}", ['outlet_id' => $w02->id])->assertSessionHas('status');
        $this->assertSame($w02->id, $a->fresh()->outlet_id);
        $this->put("/admin/qr-bungkus/{$c->id}", ['outlet_id' => $w02->id])->assertSessionHasErrors('pack');
        $this->assertSame($w07->id, $c->fresh()->outlet_id);
        $this->delete("/admin/qr-bungkus/{$d->id}")->assertSessionHasErrors('pack');
        $this->assertModelExists($d);
        $this->delete("/admin/qr-bungkus/{$a->id}")->assertRedirect('/admin/qr-bungkus');
        $this->assertModelMissing($a);

        // Per warung: atur jumlah yang benar, pindah semua sisa, hapus sisa. QR yang sudah dipindai/dipakai tidak ikut.
        $w05 = Outlet::firstOrCreate(['code' => 'W05'], ['name' => 'Warung Lima', 'area_id' => Area::first()->id, 'status' => 'active']);
        $packs->generate($w05, 10, 'w05');
        PackCode::where('outlet_id', $w05->id)->orderBy('id')->first()->update(['status' => 'used']);
        $this->put("/admin/qr-bungkus/warung/{$w05->id}", ['total' => 6])->assertSessionHas('status');
        $this->assertSame(6, PackCode::where('outlet_id', $w05->id)->count());
        $this->assertSame(1, PackCode::where('outlet_id', $w05->id)->where('status', 'used')->count());
        $this->put("/admin/qr-bungkus/warung/{$w05->id}", ['total' => 0])->assertSessionHasErrors('total');
        $this->put("/admin/qr-bungkus/warung/{$w05->id}", ['total' => 8])->assertSessionHas('status');
        $this->assertSame(8, PackCode::where('outlet_id', $w05->id)->count());
        $this->put("/admin/qr-bungkus/warung/{$w05->id}/pindah", ['outlet_id' => $w02->id])->assertSessionHas('status');
        $this->assertSame(1, PackCode::where('outlet_id', $w05->id)->count());
        $this->delete("/admin/qr-bungkus/warung/{$w02->id}")->assertSessionHas('status');
        $this->assertSame(0, PackCode::where('outlet_id', $w02->id)->where('status', 'unused')->count());
        // Tidak ada kode ganda setelah semua perubahan.
        $this->assertSame(PackCode::count(), PackCode::distinct()->count('code'));
        $this->assertTrue(ActivityLog::where('action', 'pack.total_changed')->exists());

        // Viewer hanya melihat.
        $packs->generate($w07, 1, 'viewer-uji');
        $e = PackCode::where('batch', 'viewer-uji')->firstOrFail();
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => 'viewer']));
        $this->get("/admin/qr-bungkus/{$e->id}")->assertOk();
        $this->delete("/admin/qr-bungkus/{$e->id}")->assertForbidden();
        $this->put("/admin/qr-bungkus/warung/{$w07->id}", ['total' => 1])->assertForbidden();
    }

    public function test_admin_can_delete_a_log_and_the_deletion_is_logged(): void
    {
        $this->actingAs($this->admin);
        ActivityLogger::log('ranking.closed', 'ranking', null, [], $this->admin);
        $log = ActivityLog::latest('id')->first();

        $this->delete("/admin/log/{$log->id}")->assertRedirect();

        $this->assertModelMissing($log);
        $trace = ActivityLog::latest('id')->first();
        $this->assertSame('log.deleted', $trace->action);
        $this->assertStringContainsString('Menutup peringkat', $trace->metadata['reason']);
    }

    public function test_board_only_uses_voucher_types_chosen_for_the_warung(): void
    {
        VoucherType::query()->delete();
        $kopi = VoucherType::create(['name' => 'Kopi', 'partner_label' => 'Kopi', 'value' => 10000, 'quantity' => 50, 'fulfillment' => 'mitra']);
        $laundry = VoucherType::create(['name' => 'Laundry', 'partner_label' => 'Laundry', 'value' => 20000, 'quantity' => 50, 'fulfillment' => 'mitra']);
        $token = VoucherType::create(['name' => 'Token', 'partner_label' => 'Agregator', 'value' => 20000, 'quantity' => 50, 'fulfillment' => 'agregator']);

        $prizes = app(SlotPrizeService::class);
        $outlet = $prizes->createOutlet('W90', 'Warung Uji', [Area::first()->id], [$kopi->id]);
        $prizes->fillEmptyBoards();
        $slots = $outlet->board->slots()->get();
        // Voucher mitra hanya jenis yang dipilih; token tidak dipilih sama sekali, jadi tetap dari semua jenis token.
        $this->assertTrue($slots->where('prize_type', 'voucher')->every(fn (Slot $s) => $s->voucher_type_id === $kopi->id));
        $this->assertTrue($slots->where('prize_type', 'token')->every(fn (Slot $s) => $s->voucher_type_id === $token->id));

        // Pilihan diganti lewat menu Warung: slot kosong ikut, slot yang sudah diambil tidak berubah.
        $used = $slots->where('prize_type', 'voucher')->first();
        $used->update(['status' => 'used']);
        $this->actingAs($this->admin)->put("/admin/master-data/titik/{$outlet->id}", [
            'name' => 'Warung Uji', 'whatsapp' => '081299990012', 'area_ids' => [Area::first()->id], 'voucher_type_ids' => [$laundry->id],
        ])->assertRedirect();

        $after = $outlet->board->slots()->where('prize_type', 'voucher')->get();
        $this->assertSame($kopi->id, $after->firstWhere('id', $used->id)->voucher_type_id);
        $this->assertTrue($after->where('status', '!=', 'used')->every(fn (Slot $s) => $s->voucher_type_id === $laundry->id));
    }

    public function test_photo_page_lists_claim_photos_without_approval_actions(): void
    {
        $claim = $this->rewardedClaim('voucher');
        ClaimPhoto::create(['claim_id' => $claim->id, 'path' => 'claims/uji.jpg', 'perceptual_hash' => str_repeat('0', 16), 'hash_version' => 1, 'brightness' => 120]);

        $this->actingAs($this->admin)->get('/admin/antrean-foto')->assertInertia(fn ($page) => $page
            ->component('admin/antrean-foto')
            ->where('photos.0.claim_code', $claim->claim_code)
            ->where('photos.0.photo_url', route('admin.antrean-foto.foto', $claim))
            ->missing('rejectReasons')
            ->missing('photos.0.can_undo'));
        // Aksi persetujuan sudah tidak ada.
        $this->post("/admin/antrean-foto/{$claim->id}/setujui")->assertNotFound();

        // Detail menampilkan kode voucher hadiah slot itu.
        $this->get('/admin/antrean-foto')->assertInertia(fn ($page) => $page->where('photos.0.voucher_code', $claim->voucher->code));

        // Hapus foto: catatan foto hilang dari galeri, klaim dan hadiahnya tetap, tercatat di log.
        $this->delete("/admin/antrean-foto/{$claim->id}/foto")->assertRedirect();
        $this->assertNull($claim->fresh()->photo);
        $this->assertNotNull($claim->fresh()->voucher);
        $this->assertDatabaseHas('activity_logs', ['action' => 'claim.photo_deleted', 'subject_id' => $claim->id]);
        $this->get('/admin/antrean-foto')->assertInertia(fn ($page) => $page->where('photos', []));
        $this->get('/admin/antrean-foto?warung=W99')->assertInertia(fn ($page) => $page->where('photos', []));
    }

    public function test_voucher_codes_have_no_spaces_or_dashes_and_show_on_board(): void
    {
        // Kode sudah ada di slot sebelum diklaim, dan menjadi kode voucher peserta saat diklaim.
        $slot = Slot::where('status', 'empty')->where('prize_type', '!=', 'merch')->firstOrFail();
        $prepared = $slot->voucher_code;
        $this->assertNotNull($prepared);
        $claim = $this->rewardedClaim('voucher');
        $code = $claim->voucher->code;
        $this->assertSame($claim->slot->voucher_code, $code);
        $this->assertMatchesRegularExpression('/^KGR[A-Z0-9]{6}$/', $code);
        $this->assertSame($code, RewardCreationService::normalizeCode(' '.substr($code, 0, 3).'-'.strtolower(substr($code, 3)).' '));

        $this->actingAs($this->admin)->get('/admin/papan/'.$claim->outlet->code)->assertInertia(fn ($page) => $page
            ->where('selected.slots', fn ($slots) => collect($slots)->contains(fn ($s) => $s['voucher_code'] === $code && $s['claimed'])
                && collect($slots)->contains(fn ($s) => $s['voucher_code'] !== null && ! $s['claimed'])));
    }

    public function test_admin_accounts_can_be_added_and_deactivated_but_not_self(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/pengguna/admin', ['name' => 'Admin B', 'email' => 'b@pickme.test', 'password' => 'pendek'])->assertSessionHasErrors('password');
        $this->post('/admin/pengguna/admin', ['name' => 'Admin B', 'email' => 'b@pickme.test', 'password' => 'rahasia123'])->assertRedirect();
        $b = User::where('email', 'b@pickme.test')->firstOrFail();
        $this->assertTrue($b->is_admin);

        $this->post("/admin/pengguna/admin/{$this->admin->id}/status")->assertSessionHasErrors('admin');
        $this->post("/admin/pengguna/admin/{$b->id}/status")->assertRedirect();
        $this->assertFalse($b->fresh()->is_admin);
        $this->actingAs($b->fresh())->get('/admin')->assertForbidden();
    }

    public function test_participants_can_be_edited_reset_and_blocked_but_not_created(): void
    {
        $p = $this->participant();
        $this->actingAs($this->admin);
        $this->get('/admin/pengguna?tab=peserta')->assertInertia(fn ($page) => $page->where('participants.0.id', $p->id));
        $this->get('/admin/pengguna?tab=peserta&q=zzzz')->assertInertia(fn ($page) => $page->where('participants', []));
        $this->get('/admin/pengguna?tab=peserta&q='.substr($p->whatsapp, -4))->assertInertia(fn ($page) => $page->where('participants.0.id', $p->id));
        $this->post('/admin/pengguna/peserta', ['name' => 'Baru'])->assertNotFound();

        // Halaman detail peserta: data diri dan seluruh riwayat klaim (daftar tidak lagi memuat riwayat).
        $claim = Claim::create(['participant_id' => $p->id, 'outlet_id' => Outlet::first()->id, 'claim_code' => 'KLMDTL1', 'status' => 'approved', 'submitted_at' => now()]);
        $this->get('/admin/pengguna?tab=peserta')->assertInertia(fn ($page) => $page->missing('participants.0.history'));
        $this->get("/admin/pengguna/peserta/{$p->id}")->assertInertia(fn ($page) => $page
            ->component('admin/peserta-detail')
            ->where('peserta.id', $p->id)
            ->where('history.0.code', 'KLMDTL1')
            ->where('history.0.proof_url', null)
            ->where('canAnonymize', true));
        $claim->delete();

        $this->post("/admin/pengguna/peserta/{$p->id}/pin")->assertRedirect()->assertSessionHas('partner_pin');
        $pin = session('partner_pin')['pin'];
        $this->assertTrue(Hash::check($pin, $p->fresh()->pin_hash));
        // Tautan WhatsApp ke nomor peserta dengan pesan berisi PIN baru.
        $this->assertStringStartsWith('https://wa.me/62', session('partner_pin')['wa']);
        $this->assertStringContainsString($pin, rawurldecode(session('partner_pin')['wa']));
        $this->get('/admin/pengguna?tab=peserta')->assertInertia(fn ($page) => $page->where('participants.0.wa', fn ($wa) => str_starts_with($wa, 'https://wa.me/62')));

        // Lepaskan perangkat: peserta bisa mendaftar lagi dari HP baru.
        $p->update(['fingerprint' => 'fp-lama']);
        $this->post("/admin/pengguna/peserta/{$p->id}/lepas-perangkat")->assertRedirect();
        $this->assertNull($p->fresh()->fingerprint);

        $this->post("/admin/pengguna/peserta/{$p->id}/blokir", ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post("/admin/pengguna/peserta/{$p->id}/blokir", ['reason' => 'Foto dipakai berulang'])->assertRedirect();
        $this->assertNotNull($p->fresh()->blocked_at);

        // Peserta terblokir tidak bisa masuk; yang sedang masuk dikeluarkan.
        $this->post('/participant/masuk', ['whatsapp' => $p->whatsapp, 'pin' => $pin])->assertSessionHasErrors('pin');
        $this->withSession(['participant_id' => $p->id])->get('/participant/hadiah')->assertRedirect('/participant/masuk');

        $this->post("/admin/pengguna/peserta/{$p->id}/blokir")->assertRedirect();
        $this->assertNull($p->fresh()->blocked_at);
    }

    public function test_area_can_be_deleted_only_when_unused(): void
    {
        $unused = Area::create(['name' => 'Area Kosong Hapus']);
        $used = Area::first();
        $p = $this->participant();
        $p->update(['area_id' => $used->id]);
        $this->actingAs($this->admin);

        $this->delete("/admin/master-data/area/{$used->id}")->assertSessionHasErrors('area');
        $this->assertDatabaseHas('areas', ['id' => $used->id]);

        $this->delete("/admin/master-data/area/{$unused->id}")->assertRedirect();
        $this->assertDatabaseMissing('areas', ['id' => $unused->id]);
    }

    public function test_server_search_on_log_and_photos_and_partner_can_be_edited(): void
    {
        $claim = $this->rewardedClaim('voucher');
        ClaimPhoto::create(['claim_id' => $claim->id, 'path' => 'claims/uji.jpg', 'perceptual_hash' => str_repeat('0', 16), 'hash_version' => 1, 'brightness' => 120]);
        $this->actingAs($this->admin);

        // Foto klaim: cari kode voucher (boleh dengan strip/spasi) dan nama peserta.
        $code = $claim->voucher->code;
        $this->get('/admin/antrean-foto?q='.urlencode(substr($code, 0, 3).'-'.substr($code, 3)))->assertInertia(fn ($page) => $page->where('photos.0.claim_code', $claim->claim_code));
        $this->get('/admin/antrean-foto?q=Tari')->assertInertia(fn ($page) => $page->where('photos.0.claim_code', $claim->claim_code));
        $this->get('/admin/antrean-foto?q=tidakada')->assertInertia(fn ($page) => $page->where('photos', []));

        // Mitra: ubah nama, nomor, dan jenis; tercatat di log.
        $partner = Partner::where('type', '!=', 'outlet')->firstOrFail();
        $this->put("/admin/mitra/{$partner->id}", ['name' => 'Kopi Baru Sekali', 'whatsapp' => '0812', 'type' => 'kuota'])->assertSessionHasErrors('whatsapp');
        $this->put("/admin/mitra/{$partner->id}", ['name' => 'Kopi Baru Sekali', 'whatsapp' => '081299990099', 'type' => 'kuota'])->assertRedirect();
        $this->assertSame(['Kopi Baru Sekali', '081299990099', 'kuota'], array_values($partner->fresh()->only(['name', 'whatsapp', 'type'])));

        // Akun warung: form mengirim jenis "outlet"; tetap tersimpan dan jenisnya tidak berubah.
        $outletAccount = Partner::create(['name' => 'Akun Lama', 'type' => 'outlet', 'outlet_id' => Outlet::firstOrFail()->id, 'status' => 'active']);
        $this->put("/admin/mitra/{$outletAccount->id}", ['name' => 'Akun Baru', 'whatsapp' => '081299990098', 'type' => 'outlet'])->assertSessionHasNoErrors();
        $this->assertSame(['Akun Baru', 'outlet'], array_values($outletAccount->fresh()->only(['name', 'type'])));

        // Log: cari lewat label aksi berbahasa Indonesia.
        $this->get('/admin/log?q='.urlencode('mengubah data mitra'))->assertInertia(fn ($page) => $page
            ->where('search', 'mengubah data mitra')
            ->where('logs.0.action', 'Mengubah data mitra'));
        $this->get('/admin/log?q=zzzzzz')->assertInertia(fn ($page) => $page->where('logs', []));
    }

    public function test_renaming_outlet_renames_its_outlet_account(): void
    {
        $outlet = Outlet::firstOrFail();
        $account = Partner::create(['name' => 'Nama Lama', 'type' => 'outlet', 'outlet_id' => $outlet->id, 'status' => 'active']);

        $this->actingAs($this->admin)->put("/admin/master-data/titik/{$outlet->id}", [
            'name' => 'Nama Baru',
            'whatsapp' => '081299990097',
            'area_ids' => [$outlet->area_id],
        ])->assertSessionHasNoErrors();

        $this->assertSame('Nama Baru', $outlet->fresh()->name);
        $this->assertSame('Nama Baru', $account->fresh()->name);
    }

    public function test_admin_edits_voucher_lines_shown_to_participants(): void
    {
        $this->actingAs($this->admin)
            ->post('/admin/pengaturan/kalimat-voucher', ['lines' => '  kalimat satu 

kalimat dua
'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['kalimat satu', 'kalimat dua'], Setting::voucherLines());

        $this->post('/admin/pengaturan/kalimat-voucher', ['lines' => str_repeat('a', 61)])->assertSessionHasErrors('lines');
        $this->post('/admin/pengaturan/kalimat-voucher', ['lines' => '
 
'])->assertSessionHasErrors('lines');
        $this->assertSame(['kalimat satu', 'kalimat dua'], Setting::voucherLines());

        $this->get('/participant')->assertInertia(fn ($page) => $page->where('voucherLines', ['kalimat satu', 'kalimat dua']));
    }

    public function test_admin_cannot_reject_claims(): void
    {
        $claim = $this->rewardedClaim('voucher', $this->participant(), VoucherType::where('fulfillment', 'mitra')->value('id'));
        $this->actingAs($this->admin)->post("/admin/antrean-foto/{$claim->id}/tolak", ['reason' => 'Foto bukan bungkus program'])->assertNotFound();
        $this->assertSame('approved', $claim->fresh()->status);
    }

    public function test_partner_maps_link_is_validated_and_shown_to_participant(): void
    {
        $partner = Partner::create(['name' => 'Kopi Peta', 'type' => 'umum', 'whatsapp' => '081211112222', 'status' => 'active']);
        $this->actingAs($this->admin);
        $base = ['name' => 'Kopi Peta', 'whatsapp' => '081211112222', 'type' => 'umum', 'address' => 'Jl. Sukabirus 12'];

        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://contoh.com/peta'])->assertSessionHasErrors('maps_url');
        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://maps.app.goo.gl/abc123'])->assertSessionHasNoErrors();
        $this->assertSame('Jl. Sukabirus 12', $partner->fresh()->address);
        // Titik peta: tautan pendek tanpa koordinat butuh isian manual; teks yang bukan koordinat ditolak.
        $this->assertNull($partner->fresh()->lat);
        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://maps.app.goo.gl/abc123', 'location' => 'dekat masjid'])
            ->assertSessionHasErrors('location');
        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://maps.app.goo.gl/abc123', 'location' => '-6.9741, 107.6312'])
            ->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(-6.9741, (float) $partner->fresh()->lat, 0.00001);
        // Tautan panjang Google Maps yang memuat koordinat terbaca otomatis.
        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://www.google.com/maps/place/Kopi/@-6.9755,107.6299,17z'])
            ->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(107.6299, (float) $partner->fresh()->lng, 0.00001);
        $this->put("/admin/mitra/{$partner->id}", [...$base, 'maps_url' => 'https://maps.app.goo.gl/abc123'])->assertSessionHasNoErrors();

        $claim = $this->rewardedClaim('voucher', voucherTypeId: VoucherType::where('fulfillment', 'mitra')->value('id'));
        $claim->voucher->update(['partner_id' => $partner->id]);
        $this->withSession(['participant_id' => $claim->participant_id])
            ->get('/participant/voucher/'.$claim->voucher->code)
            ->assertInertia(fn ($page) => $page->where('voucher.maps_url', 'https://maps.app.goo.gl/abc123'));
    }

    public function test_print_export_and_install_guide(): void
    {
        $this->actingAs($this->admin);
        $outlet = Outlet::first();
        $this->get('/admin/cetak-voucher')->assertInertia(fn ($page) => $page->component('admin/cetak-voucher')->where('lastExport', null));
        $csv = $this->get("/admin/cetak-voucher/ekspor?titik={$outlet->code}")->assertOk()->streamedContent();
        $this->assertSame(26, substr_count($csv, chr(10))); // header + 25 slot
        $this->assertNotNull(Setting::get('voucher_export_at'));
        // Export gambar voucher: kode per kotak untuk dicetak di kotak putih KODE UNIK (gambar dibuat di browser).
        $boards = $this->getJson("/admin/cetak-voucher/gambar?titik={$outlet->code}")->assertOk()->json('outlets');
        $this->assertCount(25, $boards[0]['slots']);
        $this->assertSame($outlet->board->slots()->where('position', 'A1')->value('code'), collect($boards[0]['slots'])->firstWhere('position', 'A1')['code']);
        $this->assertTrue(ActivityLog::where('action', 'voucher.codes_exported')->where('metadata', 'like', '%gambar%')->exists());

        $outlet->board->slots()->update(['installed_at' => null]);
        $this->get("/admin/papan/{$outlet->code}/pasang")->assertInertia(fn ($page) => $page->where('next', 'A1'));

        // Sekaligus satu warung: 25 kotak terpasang, lalu dibatalkan lagi.
        $this->post("/admin/papan/{$outlet->code}/pasang-semua", ['installed' => true])->assertSessionHas('status', fn ($s) => str_starts_with($s, '25 kotak'));
        $this->assertSame(25, $outlet->board->slots()->whereNotNull('installed_at')->count());
        $this->get("/admin/papan/{$outlet->code}/pasang")->assertInertia(fn ($page) => $page->where('next', null));
        $this->post("/admin/papan/{$outlet->code}/pasang-semua", ['installed' => false]);
        $this->assertSame(0, $outlet->board->slots()->whereNotNull('installed_at')->count());
        // Sekaligus semua warung (yang tidak diarsipkan).
        $this->post('/admin/papan-pasang-semua', ['installed' => true])->assertSessionHasNoErrors();
        $this->assertSame(0, Slot::whereNull('installed_at')->whereHas('board.outlet', fn ($q) => $q->whereNull('archived_at'))->count());
        $this->assertTrue(ActivityLog::where('action', 'slot.installed_all')->exists());
        $outlet->board->slots()->update(['installed_at' => null]);
        $this->post("/admin/papan/{$outlet->code}/pasang", ['position' => 'A1', 'installed' => true])->assertRedirect();
        $this->get("/admin/papan/{$outlet->code}/pasang")->assertInertia(fn ($page) => $page->where('next', 'A2'));
        $this->post("/admin/papan/{$outlet->code}/pasang", ['position' => 'Z9', 'installed' => true])->assertSessionHasErrors('position');
    }

    public function test_mystery_gift_admin_toggle_chance_and_pack_done(): void
    {
        $this->actingAs($this->admin);
        $this->get('/admin/mystery-gift')->assertInertia(fn ($page) => $page->component('admin/mystery-gift')->where('enabled', true));

        $this->post('/admin/mystery-gift/peluang', ['chance' => 150])->assertSessionHasErrors('chance');
        $this->post('/admin/mystery-gift/peluang', ['chance' => 30])->assertSessionHasNoErrors();
        $this->assertSame('30', (string) Setting::get('param.participant.mystery_voucher_chance'));

        $claim = $this->rewardedClaim('merch');
        $gift = Gift::create(['claim_id' => $claim->id, 'type' => 'mystery_pack', 'status' => 'pending']);
        $this->post("/admin/mystery-gift/produk/{$gift->id}/selesai")->assertRedirect();
        $this->assertSame('done', $gift->fresh()->status);

        // Dimatikan: peserta yang mencapai cap ke-5 tidak mendapat mystery gift.
        $this->post('/admin/mystery-gift/aktif');
        $this->assertFalse((bool) Setting::get('mystery_enabled', true));
        $participant = $this->participant('081200009999');
        foreach (range(1, 5) as $i) {
            $this->rewardedClaim('voucher', $participant, VoucherType::where('fulfillment', 'mitra')->value('id'));
        }
        $this->assertSame(5, $participant->fresh()->caps);
        $this->assertFalse(Voucher::whereIn('claim_id', $participant->claims()->pluck('id'))->where('source', 'mystery')->exists());
        $this->assertFalse(Gift::whereIn('claim_id', $participant->claims()->pluck('id'))->where('type', 'mystery_pack')->exists());
    }

    public function test_mystery_prizes_and_access_list_are_managed_in_cms(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/mystery-gift/hadiah', ['name' => 'Voucher barbershop', 'fulfillment' => 'mitra', 'stock' => 3])->assertSessionHasErrors('partner_id');
        $partner = Partner::create(['name' => 'Barber Rapi', 'type' => 'umum', 'status' => 'active']);
        $this->post('/admin/mystery-gift/hadiah', ['name' => 'Voucher barbershop', 'fulfillment' => 'mitra', 'partner_id' => $partner->id, 'stock' => 3, 'value' => 50000])
            ->assertSessionHasNoErrors();
        $prize = MysteryPrize::firstOrFail();
        $this->post("/admin/mystery-gift/hadiah/{$prize->id}/aktif");
        $this->assertFalse($prize->fresh()->active);
        $prize->update(['given' => 2]);
        $this->put("/admin/mystery-gift/hadiah/{$prize->id}", ['name' => 'Voucher barbershop', 'fulfillment' => 'mitra', 'partner_id' => $partner->id, 'stock' => 1])
            ->assertSessionHasErrors('stock');

        $this->post('/admin/mystery-gift/daftar', ['whatsapp' => '0812-1111-2222', 'kind' => 'block'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('mystery_access', ['whatsapp' => '081211112222', 'kind' => 'block']);
        $this->post('/admin/mystery-gift/akun', ['audience' => 'list'])->assertSessionHasNoErrors();
        $this->assertSame('list', Setting::get('mystery_audience'));
        $this->get('/admin/mystery-gift')->assertInertia(fn ($page) => $page->has('prizes', 1)->has('access', 1)->where('audience', 'list'));
    }

    public function test_generator_runs_once_and_locks(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $boards = Board::count();
        $this->post('/admin/master-data/isi-papan', ['merch' => $boards * 2, 'limited' => $boards, 'quantities' => []])->assertSessionHasNoErrors();
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('locked', false)->has('preview', 7)->where('stock.limited', $boards));

        $this->post('/admin/generator/jalankan', [])->assertSessionHasErrors('confirm');
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        $this->assertSame($boards * 25, Slot::count());
        $this->assertSame($boards * 25, Slot::distinct()->count('code'));
        $this->assertSame($boards * 2, Slot::where('prize_type', 'merch')->count());
        $this->assertSame($boards, Slot::where('prize_type', 'limited')->count());
        $this->assertSame(0, Slot::whereIn('prize_type', ['merch', 'limited'])->whereNotNull('voucher_code')->count());

        // Terkunci: tidak bisa dijalankan ulang.
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasErrors('confirm');
        $this->assertSame($boards * 25, Slot::count());
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('locked', true)->where('result.duplicates', 0));
        $this->get('/admin/generator/cetak')->assertInertia(fn ($page) => $page->has('boards', $boards));
    }

    public function test_new_voucher_type_shows_not_on_board_until_distributed_by_generator(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        // Sebagian papan sudah dipasang: kotaknya tidak boleh berganti isi.
        $installed = Slot::whereIn('prize_type', ['voucher', 'token', 'bensin'])->orderBy('id')->limit(10)->get();
        Slot::whereKey($installed->modelKeys())->update(['installed_at' => now()]);
        $before = Slot::orderBy('id')->get(['id', 'code', 'voucher_type_id'])->keyBy('id');

        $this->post('/admin/master-data/jenis-voucher', ['name' => 'Voucher Baru', 'value' => 5000, 'quantity' => 6, 'fulfillment' => 'mitra'])
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'belum masuk board'));
        $type = VoucherType::where('name', 'Voucher Baru')->firstOrFail();
        $this->get('/admin/master-data/jenis-voucher')->assertInertia(fn ($page) => $page
            ->where('types', fn ($types) => collect($types)->firstWhere('id', $type->id)['on_board'] === 0));
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('pendingTypes', fn ($t) => collect($t)->contains('id', $type->id)));

        // Jumlah di master data sama dengan isi papan, lalu jenis baru dibagikan tanpa mengurangi jenis lain secara manual.
        VoucherType::whereKeyNot($type->id)->get()->each(fn ($t) => $t->update(['quantity' => Slot::where('voucher_type_id', $t->id)->count()]));
        $typesPerBoard = fn () => Slot::whereNotNull('voucher_type_id')->where('voucher_type_id', '!=', $type->id)->get()
            ->groupBy('board_id')->map(fn ($g) => $g->pluck('voucher_type_id')->unique()->sort()->values()->all())->all();
        $beforeTypes = $typesPerBoard();
        $otherTotal = VoucherType::whereKeyNot($type->id)->sum('quantity');

        $this->post('/admin/generator/bagikan')->assertSessionHas('status', fn ($s) => str_starts_with($s, '6 kotak')
            && str_contains($s, 'Jumlah jenis lain dikurangi') && str_contains($s, 'cetak ulang'));

        $this->assertSame(6, Slot::where('voucher_type_id', $type->id)->count());
        // Papan tetap 25 kotak dan kode tidak berubah.
        $after = Slot::orderBy('id')->get(['id', 'code', 'board_id', 'voucher_type_id'])->keyBy('id');
        $this->assertSame($before->pluck('code')->all(), $after->pluck('code')->all());
        $this->assertTrue(Slot::selectRaw('board_id, count(*) as n')->groupBy('board_id')->pluck('n')->every(fn ($n) => (int) $n === 25));
        // Merata ke semua papan, dan tidak ada jenis lama yang hilang dari papan mana pun.
        $perBoard = Slot::where('voucher_type_id', $type->id)->selectRaw('board_id, count(*) as n')->groupBy('board_id')->pluck('n');
        $this->assertSame(Board::whereHas('slots')->count(), $perBoard->count());
        $this->assertLessThanOrEqual(1, $perBoard->max() - $perBoard->min());
        $this->assertSame($beforeTypes, $typesPerBoard());
        // Jumlah jenis lain berkurang sebanyak kotak yang diambil; master data tetap sama dengan isi papan.
        $this->assertSame($otherTotal - 6, (int) VoucherType::whereKeyNot($type->id)->sum('quantity'));
        VoucherType::all()->each(fn ($t) => $this->assertSame($t->quantity, Slot::where('voucher_type_id', $t->id)->count(), $t->name));
        foreach ($installed as $slot) {
            $this->assertSame($slot->voucher_type_id, $after[$slot->id]->voucher_type_id);
        }
        $this->get('/admin/master-data/jenis-voucher')->assertInertia(fn ($page) => $page
            ->where('types', fn ($types) => collect($types)->firstWhere('id', $type->id)['on_board'] === 6));
        $this->assertTrue(ActivityLog::where('action', 'generator.distribute')->exists());

        $this->actingAs(User::factory()->create(['role' => 'viewer']))->post('/admin/generator/bagikan')->assertForbidden();
    }

    public function test_new_voucher_type_mid_program_never_touches_claimed_slots(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        VoucherType::all()->each(fn ($t) => $t->update(['quantity' => Slot::where('voucher_type_id', $t->id)->count()]));
        // Satu papan: 20 dari 25 kotak sudah diklaim peserta, sisa 5.
        $board = Board::whereHas('slots')->firstOrFail();
        $claimed = $board->slots()->orderBy('id')->limit(20)->get();
        Slot::whereKey($claimed->modelKeys())->update(['status' => 'used', 'used_at' => now()]);
        $snapshot = fn () => Slot::whereKey($claimed->modelKeys())->orderBy('id')->get(['id', 'code', 'prize_type', 'voucher_type_id', 'status'])->toArray();
        $beforeClaimed = $snapshot();

        $type = VoucherType::create(['name' => 'Jenis Tengah Jalan', 'value' => 5000, 'quantity' => 40, 'fulfillment' => 'mitra']);
        $this->post('/admin/generator/bagikan');

        // Kotak yang sudah diklaim tidak berubah, papan tidak diisi ulang (tetap 25, 20 tetap terpakai).
        $this->assertSame($beforeClaimed, $snapshot());
        $this->assertSame(25, $board->slots()->count());
        $this->assertSame(20, $board->slots()->where('status', 'used')->count());
        // Jenis baru di papan ini hanya bisa masuk ke 5 kotak sisa.
        $this->assertLessThanOrEqual(5, $board->slots()->where('voucher_type_id', $type->id)->count());
        $this->assertSame(0, Slot::whereKey($claimed->modelKeys())->where('voucher_type_id', $type->id)->count());

        // Papan yang 25 kotaknya sudah habis diklaim tidak ditambah kotak dan tidak berubah sama sekali.
        $full = Board::whereHas('slots')->whereKeyNot($board->id)->firstOrFail();
        $full->slots()->update(['status' => 'used', 'used_at' => now()]);
        $fullBefore = $full->slots()->orderBy('id')->get(['id', 'code', 'voucher_type_id'])->toArray();
        VoucherType::create(['name' => 'Jenis Kedua', 'value' => 5000, 'quantity' => 40, 'fulfillment' => 'mitra']);
        $this->post('/admin/generator/bagikan');
        $this->assertSame(25, $full->slots()->count());
        $this->assertSame($fullBefore, $full->slots()->orderBy('id')->get(['id', 'code', 'voucher_type_id'])->toArray());
        $this->assertSame(25, $board->slots()->count());
    }

    public function test_admin_sets_whatsapp_contacts_in_settings(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/pengaturan/kontak', ['admin_whatsapp' => '0812345', 'whatsapp_group_url' => 'https://contoh.com'])
            ->assertSessionHasErrors(['admin_whatsapp', 'whatsapp_group_url']);
        $this->post('/admin/pengaturan/kontak', ['admin_whatsapp' => '6281299998888', 'whatsapp_group_url' => 'https://chat.whatsapp.com/AbcDef123'])
            ->assertSessionHasNoErrors();
        $this->assertTrue(ActivityLog::where('action', 'settings.contacts')->exists());

        // Nilai CMS menimpa .env saat aplikasi berjalan.
        ProgramParameters::apply();
        $this->assertSame('6281299998888', config('participant.admin_whatsapp'));
        $this->assertSame('https://chat.whatsapp.com/AbcDef123', config('participant.whatsapp_group_url'));
        $this->get('/admin/pengaturan')->assertInertia(fn ($page) => $page->where('contacts.admin_whatsapp', '6281299998888'));
    }

    public function test_production_shows_branded_error_pages(): void
    {
        config(['app.debug' => false]);
        $this->get('/alamat-yang-tidak-ada/sama-sekali')->assertNotFound()
            ->assertInertia(fn ($page) => $page->component('error')->where('status', 404));
        // Viewer membuka aksi khusus pengelola: 403 dengan halaman yang sama.
        $viewer = User::factory()->create(['is_admin' => true, 'role' => 'viewer']);
        $this->actingAs($viewer)->delete('/admin/master-data/area/1')->assertForbidden();
        // JSON tetap JSON (mis. cek QR bungkus, unduh QR).
        $this->getJson('/alamat-yang-tidak-ada')->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_admin_moves_all_boxes_of_one_voucher_type_to_another(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        VoucherType::all()->each(fn ($t) => $t->update(['quantity' => Slot::where('voucher_type_id', $t->id)->count()]));
        // "Warnet" = jenis mitra dengan kotak terbanyak; satu kotaknya sudah terpasang dan satu sudah dipakai.
        $from = VoucherType::where('fulfillment', 'mitra')->get()->sortByDesc(fn ($t) => Slot::where('voucher_type_id', $t->id)->count())->first();
        $to = VoucherType::where('fulfillment', 'mitra')->whereKeyNot($from->id)->firstOrFail();
        [$installed, $used] = Slot::where('voucher_type_id', $from->id)->orderBy('id')->take(2)->get()->all();
        $installed->update(['installed_at' => now()]);
        $used->update(['status' => 'used', 'used_at' => now()]);
        $fromCount = Slot::where('voucher_type_id', $from->id)->count();
        $toCount = Slot::where('voucher_type_id', $to->id)->count();
        $codes = Slot::orderBy('id')->pluck('code', 'id')->all();
        $outlets = Outlet::count();
        $partners = Partner::count();
        $qr = Outlet::orderBy('id')->pluck('code')->all();

        $this->post('/admin/generator/pindahkan', ['from' => $from->id, 'to' => $from->id])->assertSessionHasErrors('to');
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page
            ->where('moveTypes', fn ($t) => collect($t)->firstWhere('id', $from->id)['movable'] === $fromCount - 2));
        $this->post('/admin/generator/pindahkan', ['from' => $from->id, 'to' => $to->id])
            ->assertSessionHas('status', fn ($s) => str_starts_with($s, ($fromCount - 2).' kotak') && str_contains($s, 'Board yang berubah'));

        // Kotak terpasang dan terpakai tetap jenis lama; sisanya pindah. Kode kotak, warung, mitra, dan QR tidak berubah.
        $this->assertSame(2, Slot::where('voucher_type_id', $from->id)->count());
        $this->assertSame($from->id, $installed->fresh()->voucher_type_id);
        $this->assertSame($from->id, $used->fresh()->voucher_type_id);
        $this->assertSame($toCount + $fromCount - 2, Slot::where('voucher_type_id', $to->id)->count());
        $this->assertSame($codes, Slot::orderBy('id')->pluck('code', 'id')->all());
        $this->assertSame([$outlets, $partners, $qr], [Outlet::count(), Partner::count(), Outlet::orderBy('id')->pluck('code')->all()]);
        // Jumlah di master data ikut.
        $this->assertSame($from->quantity - ($fromCount - 2), $from->fresh()->quantity);
        $this->assertSame($to->quantity + ($fromCount - 2), $to->fresh()->quantity);
        $this->assertTrue(ActivityLog::where('action', 'generator.move')->exists());
        // Tidak ada lagi yang bisa dipindah.
        $this->post('/admin/generator/pindahkan', ['from' => $from->id, 'to' => $to->id])->assertSessionHasErrors('move');

        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => 'viewer']))
            ->post('/admin/generator/pindahkan', ['from' => $from->id, 'to' => $to->id])->assertForbidden();
    }

    public function test_admin_moves_voucher_boxes_to_merchandise(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        VoucherType::all()->each(fn ($t) => $t->update(['quantity' => Slot::where('voucher_type_id', $t->id)->count()]));
        $from = VoucherType::where('fulfillment', 'mitra')->get()->sortByDesc(fn ($t) => Slot::where('voucher_type_id', $t->id)->count())->first();
        $fromCount = Slot::where('voucher_type_id', $from->id)->count();
        $merch = Slot::where('prize_type', 'merch')->count();
        $total = Slot::count();
        $codes = Slot::orderBy('id')->pluck('code', 'id')->all();

        $this->post('/admin/generator/pindahkan', ['from' => $from->id, 'to' => 'merch', 'count' => 2])
            ->assertSessionHas('status', fn ($s) => str_starts_with($s, '2 kotak') && str_contains($s, 'Merchandise '.($merch + 2)));

        // 2 kotak jadi merchandise tanpa kode voucher; kode papan dan total kotak tetap; jumlah jenis asal dan stok merch ikut.
        $this->assertSame($merch + 2, Slot::where('prize_type', 'merch')->count());
        $this->assertSame(0, Slot::where('prize_type', 'merch')->whereNotNull('voucher_code')->count());
        $this->assertSame($fromCount - 2, Slot::where('voucher_type_id', $from->id)->count());
        $this->assertSame($from->quantity - 2, $from->fresh()->quantity);
        $this->assertSame($merch + 2, (int) Setting::get('stock_merch'));
        $this->assertSame($total, Slot::count());
        $this->assertSame($codes, Slot::orderBy('id')->pluck('code', 'id')->all());
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('stock.merch', $merch + 2));
    }

    public function test_admin_moves_limited_edition_to_merchandise_and_merchandise_to_a_voucher_type(): void
    {
        Slot::query()->delete();
        Setting::put('generator_run_at', null);
        $this->actingAs($this->admin);
        $this->post('/admin/generator/jalankan', ['confirm' => true])->assertSessionHasNoErrors();
        $limited = Slot::where('prize_type', 'limited')->count();
        $merch = Slot::where('prize_type', 'merch')->count();
        $total = Slot::count();
        $codes = Slot::orderBy('id')->pluck('code', 'id')->all();
        // Satu limited edition sudah terpasang: tidak ikut diganti.
        $installed = Slot::where('prize_type', 'limited')->firstOrFail();
        $installed->update(['installed_at' => now()]);
        $this->assertGreaterThan(1, $limited);

        $this->post('/admin/generator/pindahkan', ['from' => 'limited', 'to' => 'limited'])->assertSessionHasErrors('to');
        $this->post('/admin/generator/pindahkan', ['from' => 'limited', 'to' => 'merch'])
            ->assertSessionHas('status', fn ($s) => str_starts_with($s, ($limited - 1).' kotak Limited edition') && str_contains($s, 'Merchandise '.($merch + $limited - 1)));
        $this->assertSame(1, Slot::where('prize_type', 'limited')->count());
        $this->assertSame('limited', $installed->fresh()->prize_type);
        $this->assertSame($merch + $limited - 1, Slot::where('prize_type', 'merch')->count());
        $this->assertSame([1, $merch + $limited - 1], [(int) Setting::get('stock_limited'), (int) Setting::get('stock_merch')]);

        // Merchandise ke jenis voucher: kotaknya mendapat kode voucher seperti dari generator.
        $type = VoucherType::where('fulfillment', 'mitra')->firstOrFail();
        $before = $type->quantity;
        $this->post('/admin/generator/pindahkan', ['from' => 'merch', 'to' => $type->id, 'count' => 3])->assertSessionHasNoErrors();
        $this->assertSame($merch + $limited - 4, Slot::where('prize_type', 'merch')->count());
        $this->assertSame($before + 3, $type->fresh()->quantity);
        $this->assertSame(0, Slot::where('prize_type', 'voucher')->whereNull('voucher_code')->count());

        // Total dan kode kotak tetap.
        $this->assertSame($total, Slot::count());
        $this->assertSame($codes, Slot::orderBy('id')->pluck('code', 'id')->all());
        $this->get('/admin/generator')->assertInertia(fn ($page) => $page->where('moveTypes.1.id', 'limited')->where('moveTypes.1.movable', 0));
    }

    public function test_admin_scanning_outlet_qr_marks_it_tested(): void
    {
        $outlet = Outlet::firstOrFail();
        $this->actingAs($this->admin)->get('/'.strtolower($outlet->code))->assertRedirect('/admin/master-data/warung');
        $this->assertNotNull($outlet->fresh()->qr_tested_at);
        $this->get('/admin/master-data/warung')->assertInertia(fn ($page) => $page->where('outlets.0.qr_tested', fn ($v) => $v !== null));
    }

    public function test_mystery_gift_is_drawn_once_at_fifth_cap_and_not_everyone_wins(): void
    {
        config(['participant.mystery_voucher_chance' => 50]);
        MysteryPrize::create(['name' => 'Voucher Spotify', 'fulfillment' => 'kode', 'stock' => 500]);
        $rewards = app(RewardCreationService::class);
        $outlet = Outlet::firstOrFail();
        $mysteryOf = fn (Participant $p) => Voucher::where('source', 'mystery')->whereIn('claim_id', $p->claims()->pluck('id'))->count();

        $winners = 0;
        foreach (range(1, 60) as $n) {
            $participant = $this->participant('0813'.str_pad((string) $n, 8, '0', STR_PAD_LEFT));
            foreach (range(1, 6) as $cap) {
                $claim = Claim::create(['participant_id' => $participant->id, 'outlet_id' => $outlet->id, 'claim_code' => sprintf('KM%03d%d', $n, $cap), 'status' => 'approved']);
                $rewards->grantCap($claim);
                // Sebelum cap ke-5 tidak pernah ada mystery gift.
                if ($cap < 5) {
                    $this->assertSame(0, $mysteryOf($participant));
                }
            }
            $got = $mysteryOf($participant);
            // Diundi sekali di cap ke-5: dapat satu atau tidak sama sekali, cap ke-6 tidak mengundi ulang.
            $this->assertContains($got, [0, 1]);
            $winners += $got;
        }

        // Peluang 50%: tidak semua dapat, tapi ada yang dapat (gagal hanya bila 60 kali berturut-turut sama, ~1e-18).
        $this->assertGreaterThan(0, $winners);
        $this->assertLessThan(60, $winners);
        $this->assertSame(60 - $winners, ActivityLog::where('action', 'mystery.missed')->count());

        // Peluang 0%: tidak ada yang dapat.
        config(['participant.mystery_voucher_chance' => 0]);
        $participant = $this->participant('081399999999');
        foreach (range(1, 5) as $cap) {
            $rewards->grantCap(Claim::create(['participant_id' => $participant->id, 'outlet_id' => $outlet->id, 'claim_code' => "KZ00{$cap}", 'status' => 'approved']));
        }
        $this->assertSame(5, $participant->fresh()->caps);
        $this->assertSame(0, $mysteryOf($participant));
    }

    public function test_activity_log_bulk_export_and_delete(): void
    {
        $this->actingAs($this->admin);
        $logs = collect(range(1, 3))->map(fn ($n) => ActivityLog::create(['action' => 'settings.updated', 'actor_type' => 'system', 'subject_type' => 'settings', 'metadata' => ['n' => $n]]));
        [$a, $b, $keep] = $logs;

        // Ekspor hanya log terpilih.
        $csv = $this->get("/admin/log/ekspor?ids={$a->id},{$b->id}")->assertOk()->streamedContent();
        $this->assertSame(3, substr_count(trim($csv), chr(10)) + 1);

        $this->post('/admin/log/hapus-massal', ['ids' => []])->assertSessionHasErrors('ids');
        $this->post('/admin/log/hapus-massal', ['ids' => [$a->id, $b->id]])->assertSessionHas('status', '2 log dihapus.');
        $this->assertDatabaseMissing('activity_logs', ['id' => $a->id]);
        $this->assertDatabaseMissing('activity_logs', ['id' => $b->id]);
        $this->assertDatabaseHas('activity_logs', ['id' => $keep->id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'log.bulk_deleted', 'actor_type' => 'admin']);
    }

    public function test_dashboard_period_filter(): void
    {
        $this->actingAs($this->admin);
        $outlet = Outlet::firstOrFail();
        $participant = $this->participant();
        $make = fn (string $code, $at) => Claim::create(['participant_id' => $participant->id, 'outlet_id' => $outlet->id, 'claim_code' => $code, 'status' => 'approved', 'submitted_at' => $at]);
        Claim::query()->update(['submitted_at' => now()->subYear()]);
        $make('KLMT001', now());
        $make('KLMT002', now()->subDays(3));
        $make('KLMT003', now()->subDays(20));

        $this->get('/admin')->assertInertia(fn ($page) => $page->where('period', '7')->where('stats.claims', 2)->has('days', 7));
        $this->get('/admin?periode=hari')->assertInertia(fn ($page) => $page->where('stats.claims', 1)->has('days', (int) now()->setTimezone(Waktu::TZ)->format('G') + 1));
        $this->get('/admin?periode=30')->assertInertia(fn ($page) => $page->where('stats.claims', 3)->has('days', 30));
        $this->get('/admin?periode=semua')->assertInertia(fn ($page) => $page->where('period', 'semua')->where('stats.claims', Claim::where('status', 'approved')->count()));
        // Nilai tidak dikenal kembali ke 7 hari.
        $this->get('/admin?periode=abc')->assertInertia(fn ($page) => $page->where('period', '7'));

        // Rentang tanggal dari kalender (urutan terbalik ditukar) dan satu bulan penuh.
        $from = now()->subDays(5)->toDateString();
        $to = now()->subDays(1)->toDateString();
        $this->get("/admin?dari={$to}&sampai={$from}")->assertInertia(fn ($page) => $page
            ->where('period', 'rentang')->where('range.from', $from)->where('range.to', $to)->where('stats.claims', 1)->has('days', 5));
        $this->get('/admin?dari='.now()->startOfMonth()->toDateString().'&sampai='.now()->endOfMonth()->toDateString())
            ->assertInertia(fn ($page) => $page->where('period', 'rentang')->has('days', now()->daysInMonth));
        $this->get('/admin?dari=bukan-tanggal&sampai=2026-01-01')->assertInertia(fn ($page) => $page->where('period', '7')->where('range', null));
    }

    public function test_admin_map_shows_area_circles_with_participant_counts(): void
    {
        $this->actingAs($this->admin);
        $area = Area::first();
        $a = $this->participant('081277770001');
        $a->update(['area_id' => $area->id]);
        $b = $this->participant('081277770002');
        $b->update(['area_id' => $area->id]);
        $outlet = Outlet::firstOrFail();
        $outletArea = Area::findOrFail($outlet->area_id);
        Claim::create(['participant_id' => $a->id, 'outlet_id' => $outlet->id, 'claim_code' => 'KLMP001', 'status' => 'approved']);
        Claim::create(['participant_id' => $a->id, 'outlet_id' => $outlet->id, 'claim_code' => 'KLMP002', 'status' => 'approved']);

        // Titik tengah dan radius area diisi admin di Master data > Area; lat dan lng harus berpasangan.
        $this->post("/admin/master-data/area/{$area->id}/titik", ['lat' => '-6.9755', 'lng' => ''])->assertSessionHasErrors('lng');
        $this->post("/admin/master-data/area/{$area->id}/titik", ['lat' => '-6.9755', 'lng' => '107.6262', 'radius' => '5'])->assertSessionHasErrors('radius');
        // Dialog Ubah area menyimpan nama sekaligus titik dan radius.
        $this->put("/admin/master-data/area/{$area->id}", ['name' => $area->name, 'lat' => '-6.9755', 'lng' => '107.6262', 'radius' => '450'])->assertSessionHasNoErrors();
        $this->get('/admin/master-data/area')->assertInertia(fn ($page) => $page
            ->where('areas', fn ($rows) => collect($rows)->firstWhere('id', $area->id)['radius'] === '450'));

        $this->get('/admin/peta')->assertInertia(fn ($page) => $page->component('admin/peta')
            ->missing('participantPoints')
            ->where('areas', function ($rows) use ($area) {
                $row = collect($rows)->firstWhere('id', $area->id);

                return $row['lat'] === -6.9755 && $row['radius'] === 450 && $row['participants'] >= 2;
            })
            ->where('outlets', fn ($rows) => in_array($outletArea->id, collect($rows)->firstWhere('id', $outlet->id)['area_ids'], true))
            // Peserta unik per warung: dua klaim dari peserta yang sama dihitung satu.
            ->where("participantsByOutlet.{$outlet->id}", 1));

        // Area baru langsung dengan titik dan radius.
        $this->post('/admin/master-data/area', ['name' => 'Area Lingkar', 'lat' => '-6.97', 'lng' => '107.63', 'radius' => '300'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('areas', ['name' => 'Area Lingkar', 'radius_m' => 300]);

        $csv = $this->get('/admin/peta/ekspor')->assertOk()->streamedContent();
        $this->assertStringContainsString("{$area->name},2", $csv);
        $this->assertStringContainsString("{$outlet->code} · {$outlet->name}", $csv);
        $this->assertStringNotContainsString('081277770001', $csv);
    }
}
