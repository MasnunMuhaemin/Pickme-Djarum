<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Hanya akun admin pertama (super admin), tanpa data contoh. Untuk server sungguhan:
 *   php artisan db:seed --class=AdminAccountSeeder --force
 * Email, nama, dan password dari .env (ADMIN_EMAIL, ADMIN_NAME, ADMIN_PASSWORD). Dijalankan ulang = password direset.
 */
class AdminAccountSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_EMAIL');
        $password = env('ADMIN_PASSWORD');
        if (! $email || ! $password || strlen($password) < 10) {
            // Tanpa ini akun admin di server sungguhan bisa memakai password bawaan yang mudah ditebak.
            throw new \RuntimeException('Isi ADMIN_EMAIL dan ADMIN_PASSWORD (minimal 10 karakter) di .env dulu.');
        }

        User::updateOrCreate(
            ['email' => $email],
            [
                'name' => env('ADMIN_NAME', 'Admin'),
                'password' => Hash::make($password),
                'is_admin' => true,
                'role' => User::ROLE_SUPER,
                'email_verified_at' => now(),
            ],
        );
        $this->command?->info("Akun admin {$email} siap. Masuk di halaman login CMS.");
    }
}
