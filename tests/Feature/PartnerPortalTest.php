<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Area;
use App\Models\Claim;
use App\Models\Outlet;
use App\Models\Participant;
use App\Models\Partner;
use App\Models\PartnerPayout;
use App\Models\Slot;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherType;
use Database\Seeders\CustomerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Halaman mitra (PRD bagian 12): masuk PIN, cek dan tukar kode, foto bukti, rekap, antrean top up. */
class PartnerPortalTest extends TestCase
{
    use RefreshDatabase;

    private Partner $kopi;

    private int $slotIndex = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CustomerSeeder::class);
        Storage::fake('local');
        $this->kopi = Partner::create(['name' => 'Kopi Groei', 'type' => 'umum', 'pin_hash' => Hash::make('2580'), 'status' => 'active']);
    }

    private function voucher(Partner $partner, string $code, string $status = 'sent', string $fulfillment = 'mitra'): Voucher
    {
        $type = VoucherType::create(['name' => 'Kopi Groei', 'partner_id' => $partner->id, 'value' => 30000, 'quantity' => 10, 'fulfillment' => $fulfillment]);
        $participant = Participant::create([
            'name' => 'Raka Pratama', 'whatsapp' => '0812'.random_int(10000000, 99999999), 'birth_date' => '2000-01-01',
            'area_id' => Area::first()->id, 'pin_hash' => Hash::make('4826'),
        ]);
        $claim = Claim::create([
            'participant_id' => $participant->id, 'outlet_id' => Outlet::first()->id,
            'slot_id' => Slot::orderBy('id')->skip($this->slotIndex++)->first()->id, 'code' => 'ABC123', 'status' => 'approved',
        ]);

        return Voucher::create([
            'claim_id' => $claim->id, 'code' => $code, 'type' => 'voucher', 'status' => $status,
            'voucher_type_id' => $type->id, 'partner_id' => $partner->id, 'value' => 30000,
        ]);
    }

    public function test_outlet_voucher_issued_before_outlet_account_can_still_be_redeemed(): void
    {
        $outlet = Outlet::first();
        $orphan = $this->voucher($this->kopi, 'KGRORPHAN1');
        $orphan->voucherType->update(['partner_id' => null]);
        $orphan->update(['partner_id' => null]);
        // Pulsa/kuota tanpa mitra di warung yang sama tidak boleh ikut diserahkan ke akun warung.
        $kuota = $this->voucher($this->kopi, 'KGRKUOTA01', 'pending_data', 'kuota');
        $kuota->update(['partner_id' => null]);

        // Akun warung dibuat admin belakangan: voucher warung lama langsung diserahkan ke akun ini.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/admin/mitra', ['name' => 'Bu Imas', 'type' => 'outlet', 'outlet_id' => $outlet->id, 'whatsapp' => '081211112222'])->assertRedirect();
        $account = Partner::where('outlet_id', $outlet->id)->where('type', 'outlet')->firstOrFail();
        $this->assertSame($account->id, $orphan->fresh()->partner_id);
        $this->assertNull($kuota->fresh()->partner_id);

        // Lapis kedua: voucher tanpa mitra yang muncul belakangan tetap bisa dicek dan ditukar di akun warung tempat klaim.
        $late = $this->voucher($this->kopi, 'KGRORPHAN2');
        $late->update(['partner_id' => null]);
        $account->update(['pin_hash' => Hash::make('1357')]);
        $this->login('1357');
        $this->post('/mitra/cek', ['code' => 'KGRORPHAN2'])->assertRedirect('/mitra/kode/KGRORPHAN2');
        $this->post('/mitra/kode/KGRORPHAN2/tukar');
        $this->assertSame('redeemed', $late->fresh()->status);
        $this->assertSame($account->id, $late->fresh()->partner_id);
    }

    private function login(string $pin = '2580')
    {
        return $this->post('/mitra/masuk', ['pin' => $pin]);
    }

    public function test_login_with_pin_and_wrong_pin_is_limited(): void
    {
        $this->get('/mitra')->assertRedirect('/mitra/masuk');
        $this->login('1111')->assertSessionHasErrors(['pin' => 'PIN salah.']);
        $this->login()->assertRedirect('/mitra');
        $this->get('/mitra')->assertInertia(fn ($page) => $page->component('partner/cek')->where('partner.name', 'Kopi Groei'));

        $this->post('/mitra/keluar');
        foreach (range(1, 5) as $i) {
            $this->login('1111');
        }
        // Setelah batas percobaan, PIN benar pun ditolak sementara.
        $this->login()->assertSessionHasErrors('pin');
    }

    public function test_inactive_partner_cannot_log_in(): void
    {
        $this->kopi->update(['status' => 'inactive']);
        $this->login()->assertSessionHasErrors('pin');
    }

    public function test_check_states_and_redeem_only_once(): void
    {
        $this->voucher($this->kopi, 'KGRVALID1');
        $other = Partner::create(['name' => 'Laundry', 'type' => 'umum', 'status' => 'active']);
        $this->voucher($other, 'KGROTHER1');
        $this->login();

        $this->post('/mitra/cek', ['code' => 'kgr-valid 1'])->assertRedirect('/mitra/kode/KGRVALID1');
        $this->get('/mitra/kode/KGRVALID1')->assertInertia(fn ($page) => $page->component('partner/kode')->where('voucher.holder', 'Raka')->where('voucher.value', 'Rp30.000'));
        // Kode yang tidak bisa ditukar: popup di atas Cek kode.
        $this->post('/mitra/cek', ['code' => 'KGROTHER1'])->assertRedirect('/mitra')->assertSessionHas('mitra_check', ['state' => 'not_mine', 'code' => 'KGROTHER1']);
        $this->get('/mitra')->assertInertia(fn ($page) => $page->where('result.state', 'not_mine'));
        $this->get('/mitra/kode/NOPE12345')->assertRedirect('/mitra')->assertSessionHas('mitra_check.state', 'unknown');

        $this->post('/mitra/kode/KGRVALID1/tukar')->assertRedirect('/mitra')->assertSessionHas('mitra_redeemed.code', 'KGRVALID1');
        $this->get('/mitra')->assertInertia(fn ($page) => $page->where('redeemed.holder', 'Raka'));
        $this->assertSame('redeemed', Voucher::where('code', 'KGRVALID1')->value('status'));
        $this->post('/mitra/kode/KGRVALID1/tukar')->assertSessionHas('mitra_check.state', 'redeemed');
        $this->get('/mitra/kode/KGRVALID1')->assertRedirect('/mitra')->assertSessionHas('mitra_check.state', 'redeemed');

        // Voucher mitra lain tidak bisa ditukar di sini.
        $this->post('/mitra/kode/KGROTHER1/tukar');
        $this->assertSame('sent', Voucher::where('code', 'KGROTHER1')->value('status'));
    }

    public function test_super_admin_redeems_for_partner_and_can_cancel_before_recap(): void
    {
        $voucher = $this->voucher($this->kopi, 'KGRADMIN01');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        $this->post('/admin/mitra/tukar/cari', ['mitra' => $this->kopi->id, 'kode' => 'kgr-admin 01'])
            ->assertRedirect('/admin/mitra/tukar?mitra='.$this->kopi->id)
            ->assertSessionHas('admin_redemption.code', 'KGRADMIN01');

        $this->post('/admin/mitra/tukar/simpan', [
            'mitra' => $this->kopi->id,
            'kode' => 'KGRADMIN01',
            'photo' => UploadedFile::fake()->image('bukti.jpg'),
        ])->assertSessionHas('status');

        $voucher->refresh();
        $this->assertSame('redeemed', $voucher->status);
        $this->assertNotNull($voucher->redeemed_at);
        $this->assertSame('proofs/'.$voucher->id.'.jpg', $voucher->proof_path);
        $this->assertTrue(ActivityLog::where('action', 'voucher.redeemed')->where('actor_type', 'admin')->where('actor_id', $admin->id)->exists());

        // Salah input bisa dibatalkan selama rekap minggu itu belum dibuat.
        $this->post("/admin/mitra/tukar/{$voucher->id}/batal")->assertSessionHas('status');
        $voucher->refresh();
        $this->assertSame('sent', $voucher->status);
        $this->assertNull($voucher->redeemed_at);
        $this->assertNull($voucher->proof_path);
        $this->assertFalse(Storage::disk('local')->exists('proofs/'.$voucher->id.'.jpg'));
    }

    public function test_only_super_admin_can_redeem_for_partner(): void
    {
        $voucher = $this->voucher($this->kopi, 'KGRADMIN02');
        $this->actingAs(User::factory()->create(['is_admin' => true, 'role' => 'operator']));

        $this->post('/admin/mitra/tukar/simpan', ['mitra' => $this->kopi->id, 'kode' => 'KGRADMIN02'])->assertForbidden();
        $this->assertSame('sent', $voucher->fresh()->status);
    }

    public function test_cancel_is_refused_when_partner_recap_already_exists(): void
    {
        $voucher = $this->voucher($this->kopi, 'KGRADMIN03');
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->post('/admin/mitra/tukar/simpan', ['mitra' => $this->kopi->id, 'kode' => 'KGRADMIN03'])->assertSessionHas('status');

        PartnerPayout::create([
            'partner_id' => $this->kopi->id,
            'week_start' => now()->startOfWeek(),
            'redeemed_count' => 1,
            'total_value' => 30000,
            'status' => 'menunggu_bayar',
        ]);

        $this->post("/admin/mitra/tukar/{$voucher->id}/batal")->assertSessionHasErrors('cancel');
        $this->assertSame('redeemed', $voucher->fresh()->status);
    }

    public function test_voucher_expiry_can_be_configured(): void
    {
        config(['participant.voucher_expiry_days' => 2]);
        $voucher = $this->voucher($this->kopi, 'KGREXPIRE1');
        $voucher->update(['sent_at' => now()->subDays(3)]);
        $this->login();

        $this->post('/mitra/cek', ['code' => 'KGREXPIRE1'])->assertSessionHas('mitra_check.state', 'expired');

        // 0 hari = nonaktif, kode lama bisa ditukar lagi.
        config(['participant.voucher_expiry_days' => 0]);
        $this->post('/mitra/cek', ['code' => 'KGREXPIRE1'])->assertRedirect('/mitra/kode/KGREXPIRE1');
    }

    public function test_proof_photo_and_weekly_recap(): void
    {
        $this->voucher($this->kopi, 'KGRPHOTO1');
        $this->login();
        $this->post('/mitra/kode/KGRPHOTO1/tukar');

        $this->get('/mitra/rekap')->assertInertia(fn ($page) => $page->where('current.count', 1)->where('current.photos', 0)->where('current.status', 'berjalan'));

        $this->post('/mitra/kode/KGRPHOTO1/foto', ['photo' => UploadedFile::fake()->image('bukti.jpg', 640, 480)])
            ->assertRedirect('/mitra/kode/KGRPHOTO1/selesai');
        $voucher = Voucher::where('code', 'KGRPHOTO1')->first();
        Storage::disk('local')->assertExists($voucher->proof_path);

        $week = now()->startOfWeek()->toDateString();
        $this->get("/mitra/rekap/{$week}")->assertInertia(fn ($page) => $page->where('week.photos', 1)->where('rows.0.has_photo', true));
        $this->get('/mitra/bukti/KGRPHOTO1')->assertOk();

        // Bukti tukar mitra tampil di riwayat klaim halaman detail peserta (CMS) dan bisa dibuka admin.
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get("/admin/pengguna/peserta/{$voucher->claim->participant_id}")->assertInertia(fn ($page) => $page
            ->where('history', fn ($rows) => collect($rows)->contains(fn ($r) => $r['voucher_code'] === 'KGRPHOTO1'
                && $r['partner'] === 'Kopi Groei' && $r['redeemed_at'] !== null
                && $r['proof_url'] === route('admin.mitra.bukti-tukar', $voucher))));
        $this->get(route('admin.mitra.bukti-tukar', $voucher))->assertOk();
        $this->get('/admin/semua-klaim?q=KGRPHOTO1')->assertInertia(fn ($page) => $page
            ->where('claims.data.0.voucher_code', 'KGRPHOTO1')
            ->where('claims.data.0.proof_url', route('admin.mitra.bukti-tukar', $voucher)));

        // Halaman detail klaim berdiri sendiri, dengan foto bukti tukar dari mitra.
        $this->get("/admin/semua-klaim/{$voucher->claim_id}")->assertInertia(fn ($page) => $page
            ->component('admin/klaim-detail')
            ->where('claim.voucher_code', 'KGRPHOTO1')
            ->where('claim.partner', 'Kopi Groei')
            ->where('claim.proof_url', route('admin.mitra.bukti-tukar', $voucher))
            ->where('statusLabel', 'Disetujui'));
        $this->get('/admin/semua-klaim/999999')->assertNotFound();
    }

    public function test_recap_lists_every_week_since_partner_started_with_month(): void
    {
        $this->kopi->forceFill(['created_at' => now()->subWeeks(10)])->save();
        $this->login();

        $this->get('/mitra/rekap')->assertInertia(fn ($page) => $page
            ->has('previous', 10)
            ->where('previous.0.label', 'Minggu lalu')
            ->where('previous.9.month', now()->subWeeks(10)->startOfWeek()->format('Y-m')));
    }

    public function test_kuota_top_up_by_partner_or_admin(): void
    {
        $kuota = Partner::create(['name' => 'Pulsa Jaya', 'type' => 'kuota', 'pin_hash' => Hash::make('3690'), 'status' => 'active']);
        $done = $this->voucher($kuota, 'KGRKUOTA1', 'pending_process', 'kuota');
        $wrong = $this->voucher($kuota, 'KGRKUOTA2', 'pending_process', 'kuota');
        $done->update(['destination' => '081234567890']);

        // Mitra biasa tidak punya antrean.
        $this->login();
        $this->get('/mitra/antrean')->assertForbidden();
        $this->post('/mitra/keluar');

        // Mitra kuota melihat antrean; kode pulsa/kuota tidak ditukar lewat cek kode.
        $this->login('3690');
        $this->get('/mitra/antrean')->assertInertia(fn ($page) => $page->component('partner/antrean')->has('items', 2));
        $this->get('/mitra/kode/KGRKUOTA1')->assertSessionHas('mitra_check.state', 'unknown');
        $extra = $this->voucher($kuota, 'KGRKUOTA9', 'pending_process', 'kuota');
        $this->post("/mitra/antrean/{$extra->id}/selesai")->assertSessionHas('status', 'Top up ditandai selesai');
        $this->assertSame('done', $extra->fresh()->status);
        $this->assertNotNull($extra->fresh()->redeemed_at);
        $this->post('/mitra/keluar');

        // Admin juga bisa menyelesaikan top up yang sama dari CMS.

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->get('/admin/pemenuhan?tab=topup')->assertInertia(fn ($page) => $page->has('rows.topup', 2)->where('counts.topup', 2));
        $this->post("/admin/pemenuhan/topup/{$done->id}/selesai")->assertSessionHas('status', 'Top up ditandai selesai.');
        $this->assertSame('done', $done->fresh()->status);

        $this->post("/admin/pemenuhan/topup/{$wrong->id}/nomor-salah");
        $this->assertSame('rejected', $wrong->fresh()->status);

        // Keduanya keluar dari antrean tapi tetap tercatat di Riwayat tab Top up, dengan aksi adminnya.
        $this->get('/admin/pemenuhan?tab=topup')->assertInertia(fn ($page) => $page->where('rows.topup', [])->where('counts.topup', 0));
        $this->get('/admin/pemenuhan?tab=topup&lihat=riwayat')->assertInertia(fn ($page) => $page
            // Termasuk top up yang diselesaikan mitra kuota di awal test.
            ->where('historyCounts.topup', 3)
            ->where('rows.topup', fn ($rows) => collect($rows)->firstWhere('id', $done->id)['processed']['action'] === 'Menandai sudah di-top up'
                && collect($rows)->firstWhere('id', $wrong->id)['processed']['action'] === 'Menandai nomor tidak bisa diisi'
                && collect($rows)->firstWhere('id', $done->id)['label'] === 'Sudah di-top up'
                && collect($rows)->contains(fn ($r) => str_starts_with($r['processed']['by'] ?? '', 'Mitra '))));
        $this->assertSame(1, $wrong->fresh()->failed_attempts);

        // Setelah batas salah: Perlu bantuan, admin isi nomor yang benar lalu kembali ke antrean.
        $wrong->update(['status' => 'needs_admin']);
        $this->post("/admin/pemenuhan/bantuan/{$wrong->id}", ['destination' => '081299998888'])->assertSessionHasNoErrors();
        $this->assertSame('pending_process', $wrong->fresh()->status);
        $this->assertSame('081299998888', $wrong->fresh()->destination);
    }

    public function test_participant_fills_phone_number_for_kuota(): void
    {
        $kuota = Partner::create(['name' => 'Pulsa Jaya', 'type' => 'kuota', 'status' => 'active']);
        $voucher = $this->voucher($kuota, 'KGRKUOTA3', 'pending_data', 'kuota');
        $this->withSession(['participant_id' => $voucher->claim->participant_id]);

        $this->get("/participant/nomor-tujuan/{$voucher->id}")->assertInertia(fn ($page) => $page->where('voucher.kuota', true)->where('reward.kind', 'kuota'));
        $this->post("/participant/nomor-tujuan/{$voucher->id}", ['destination' => '12345678', 'destination_confirmation' => '12345678'])
            ->assertSessionHasErrors('destination');
        $this->post("/participant/nomor-tujuan/{$voucher->id}", ['destination' => '081299998888', 'destination_confirmation' => '081299998888'])
            ->assertRedirect('/participant/terima-kasih');
        $this->assertSame('pending_process', $voucher->fresh()->status);
    }
}
