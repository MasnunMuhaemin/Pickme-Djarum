<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Izin per akun Admin: menu yang bisa dibuka, menu yang aksinya bisa dipakai (Ubah), export, dan nomor WA lengkap.
 * Disimpan di settings ("admin_access.{id}"), jadi tanpa migrasi. Akun tanpa catatan mendapat akses penuh, sama seperti
 * sebelum fitur ini ada; akun lama berperan viewer tetap hanya melihat. Super admin selalu penuh.
 */
class AdminAccess
{
    /**
     * Kunci menu (sama dengan sidebar) => label, pola nama route, dan penjelasan aksi "Ubah" (null: menu hanya dilihat).
     * Beranda selalu terbuka.
     */
    public const MENUS = [
        'antrean-foto' => ['Antrean foto', ['admin.antrean-foto', 'admin.antrean-foto.*'], 'Hapus foto klaim'],
        'semua-klaim' => ['Semua klaim', ['admin.semua-klaim', 'admin.semua-klaim.*'], null],
        'pemenuhan' => ['Pemenuhan dan kirim voucher', ['admin.pemenuhan', 'admin.pemenuhan.*', 'admin.kirim-voucher', 'admin.kirim-voucher.*'], 'Tandai selesai/gagal, serahkan bensin, kirim barang, tandai voucher terkirim'],
        'papan' => ['Board dan kotak', ['admin.papan', 'admin.papan.*', 'admin.cetak-voucher', 'admin.cetak-voucher.*'], 'Tandai kotak terpasang'],
        'pembayaran' => ['Mitra dan pembayaran', ['admin.pembayaran', 'admin.pembayaran.*', 'admin.mitra', 'admin.mitra.*', 'admin.master-data.mitra', 'admin.master-data.mitra.*'], 'Tambah/ubah mitra, reset PIN, tandai dibayar, koreksi'],
        'pengguna' => ['Peserta', ['admin.pengguna', 'admin.pengguna.*'], 'Ubah data, ganti WA, reset PIN, blokir, lepas perangkat'],
        'peringkat' => ['Peringkat', ['admin.peringkat', 'admin.peringkat.*'], 'Tutup periode peringkat'],
        'mystery-gift' => ['Mystery gift', ['admin.mystery-gift', 'admin.mystery-gift.*'], 'Aktif/nonaktif, peluang, hadiah, kirim kode'],
        'md-warung' => ['Warung', ['admin.master-data.warung', 'admin.master-data.warung.*', 'admin.master-data.titik.*'], 'Tambah/ubah/arsipkan warung'],
        'qr-bungkus' => ['QR produk', ['admin.qr-bungkus', 'admin.qr-bungkus.*'], 'Buat/pindah/hapus QR, matikan wajib QR'],
        'peta' => ['Peta', ['admin.peta', 'admin.peta.*'], null],
        'md-area' => ['Master data: ringkasan dan area', ['admin.master-data', 'admin.master-data.area', 'admin.master-data.area.*'], 'Tambah/ubah/hapus area, titik dan radius'],
        'md-voucher' => ['Master data: jenis voucher', ['admin.master-data.jenis-voucher', 'admin.master-data.jenis.*'], 'Tambah/ubah/hapus jenis voucher'],
        'md-isi' => ['Master data: isi board', ['admin.master-data.isi-papan', 'admin.master-data.isi-papan.*'], 'Simpan isi board'],
        'md-generator' => ['Generator kode', ['admin.generator', 'admin.generator.*'], 'Jalankan, isi, bagikan, pindahkan kotak'],
        'log' => ['Log aktivitas', ['admin.log', 'admin.log.*'], 'Hapus log'],
        'pengaturan' => ['Pengaturan', ['admin.pengaturan', 'admin.pengaturan.*', 'admin.darurat.*'], 'Ubah pengaturan dan tombol Darurat'],
    ];

    /** @return array{open: list<string>, edit: list<string>, export: bool, wa: bool} */
    public static function of(User $user): array
    {
        $all = array_keys(self::MENUS);
        $editable = array_keys(array_filter(self::MENUS, fn ($menu) => $menu[2] !== null));
        if ($user->isSuperAdmin()) {
            return ['open' => $all, 'edit' => $editable, 'export' => true, 'wa' => true];
        }
        $saved = json_decode((string) Setting::get("admin_access.{$user->id}", ''), true);
        if (! is_array($saved)) {
            $viewer = $user->role === User::ROLE_VIEWER;

            return ['open' => $all, 'edit' => $viewer ? [] : $editable, 'export' => ! $viewer, 'wa' => ! $viewer];
        }
        $open = array_values(array_intersect($all, (array) ($saved['open'] ?? [])));

        return [
            'open' => $open,
            'edit' => array_values(array_intersect($editable, $open, (array) ($saved['edit'] ?? []))),
            'export' => (bool) ($saved['export'] ?? false),
            'wa' => (bool) ($saved['wa'] ?? false),
        ];
    }

    /** @param  array{open?: list<string>, edit?: list<string>, export?: bool, wa?: bool}  $access */
    public static function save(User $user, array $access): void
    {
        Setting::put("admin_access.{$user->id}", json_encode([
            'open' => array_values($access['open'] ?? []),
            'edit' => array_values(array_intersect($access['edit'] ?? [], $access['open'] ?? [])),
            'export' => (bool) ($access['export'] ?? false),
            'wa' => (bool) ($access['wa'] ?? false),
        ]));
    }

    /** Halaman boleh dibuka dan, untuk aksi (bukan GET), menu itu boleh diubah. */
    public static function allows(Request $request): bool
    {
        $access = self::of($request->user());
        foreach (self::MENUS as $key => $menu) {
            if ($request->routeIs(...$menu[1])) {
                return in_array($key, $access['open'], true) && ($request->isMethodSafe() || in_array($key, $access['edit'], true));
            }
        }

        return true;
    }

    /** @return list<array{key: string, label: string, edit: ?string}> Untuk daftar centang di form akun admin. */
    public static function options(): array
    {
        return collect(self::MENUS)->map(fn ($menu, $key) => ['key' => $key, 'label' => $menu[0], 'edit' => $menu[2]])->values()->all();
    }
}
