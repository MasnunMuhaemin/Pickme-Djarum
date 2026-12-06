<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CustomerSeeder;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Mode subdomain: peserta di domain utama, mitra di mitra., admin di sipemburu., tanpa awalan alamat. */
class SubdomainTest extends TestCase
{
    use RefreshDatabase;

    private const ENV = ['APP_DOMAIN' => 'pick.test', 'PARTNER_DOMAIN' => 'mitra.pick.test', 'ADMIN_DOMAIN' => 'sipemburu.pick.test'];

    public function createApplication(): Application
    {
        // Route dibaca dari config saat aplikasi dibuat, jadi env domain diisi sebelumnya.
        foreach (self::ENV as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $_SERVER[$key] = $value;
        }

        return parent::createApplication();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Kembali ke mode satu domain (bukan dihapus: tanpa nilai, .env lokal yang berisi domain asli akan terbaca).
        foreach (array_keys(self::ENV) as $key) {
            putenv("{$key}=");
            $_ENV[$key] = $_SERVER[$key] = '';
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([CustomerSeeder::class, AdminSeeder::class]);
    }

    public function test_each_role_lives_on_its_own_subdomain_without_prefix(): void
    {
        $admin = User::where('is_admin', true)->firstOrFail();

        // Admin: tamu diarahkan ke login di sipemburu; setelah masuk, halaman tanpa awalan /admin.
        $this->get('http://sipemburu.pick.test/')->assertRedirect('http://sipemburu.pick.test/login');
        $this->actingAs($admin)->get('http://sipemburu.pick.test/')->assertInertia(fn ($page) => $page->component('admin/beranda'));
        $this->actingAs($admin)->get('http://sipemburu.pick.test/pemenuhan')->assertOk()
            ->assertSee('data-admin-base=""', false);
        // Halaman admin tidak ada di subdomain mitra maupun domain peserta.
        $this->actingAs($admin)->get('http://mitra.pick.test/pemenuhan')->assertNotFound();
        // Alamat lama dialihkan ke subdomainnya.
        $this->get('http://pick.test/admin/pemenuhan?tab=token')->assertRedirect('http://sipemburu.pick.test/pemenuhan?tab=token')->assertStatus(301);
        $this->get('http://pick.test/mitra/masuk')->assertRedirect('http://mitra.pick.test/masuk');
        $this->get('http://pick.test/participant/scan')->assertRedirect('/scan');

        // Alamat QR warung yang dibuat dari CMS selalu memakai domain peserta.
        $this->actingAs($admin)->get('http://sipemburu.pick.test/master-data/warung')
            ->assertInertia(fn ($page) => $page->where('outlets.0.qr', fn ($qr) => str_starts_with($qr, 'http://pick.test/')));

        // Mitra dan peserta tanpa awalan.
        $this->get('http://mitra.pick.test/masuk')->assertInertia(fn ($page) => $page->component('partner/masuk'));
        $this->get('http://pick.test/')->assertInertia(fn ($page) => $page->component('participant/home'));
        $this->get('http://pick.test/w07')->assertRedirect();
        $this->get('http://sipemburu.pick.test/w07')->assertNotFound();
    }
}
