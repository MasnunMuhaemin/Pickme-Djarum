<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\Outlet;
use App\Models\PackCode;
use App\Models\PackScan;
use App\Models\Participant;
use App\Models\Setting;
use App\Support\Waktu;
use Illuminate\Support\Facades\DB;

/**
 * QR di bungkus rokok. Isi QR: "PKR-" + 10 karakter acak (tanpa 0/O/1/I/L supaya tidak tertukar saat dibaca manusia).
 * Wajib untuk setiap klaim, khusus warung pemiliknya, dan hanya bisa dipakai sekali.
 */
class PackCodeService
{
    public const PREFIX = 'PKR-';

    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const LENGTH = 10;

    /** Pesan untuk peserta per hasil pengecekan. */
    public const MESSAGES = [
        'unreadable' => 'QR tidak terbaca. Pastikan QR di produk terlihat jelas, tidak silau, lalu foto ulang.',
        'outlet_qr' => 'Ini QR warung. Arahkan kamera ke QR di produk.',
        'unknown' => 'QR tidak dikenal. Pastikan produk dari program PICKME.',
        'wrong_outlet' => 'QR produk ini untuk warung lain.',
        'used' => 'QR produk ini sudah dipakai. Satu QR hanya untuk satu klaim.',
        'ok' => 'QR berhasil diverifikasi.',
    ];

    /** Ambil kode PKR dari isi QR (boleh berupa teks lain yang memuat kode). */
    public static function extract(?string $raw): ?string
    {
        return preg_match('/PKR-[2-9A-HJKMNP-Z]{'.self::LENGTH.'}/', strtoupper((string) $raw), $m) ? $m[0] : null;
    }

    /** QR papan warung berisi alamat seperti https://domain/W07. */
    private static function isOutletQr(string $raw): bool
    {
        $last = strtoupper(basename((string) parse_url(trim($raw), PHP_URL_PATH)));

        return $last !== '' && Outlet::where('code', $last)->exists();
    }

    /**
     * Cek QR bungkus. Dengan $reserve, pemindaian pertama yang valid langsung mengunci QR ke peserta ini
     * (status reserved), sehingga QR tidak bisa dicoba akun lain; pemiliknya tetap bisa foto/kirim ulang.
     *
     * @return array{0: string, 1: ?PackCode}
     */
    public function check(?string $raw, Outlet $outlet, ?Participant $participant = null, bool $reserve = false): array
    {
        if (trim((string) $raw) === '') {
            return ['unreadable', null];
        }
        $code = self::extract($raw);
        if (! $code) {
            return [self::isOutletQr((string) $raw) ? 'outlet_qr' : 'unknown', null];
        }
        if (! $reserve || ! $participant) {
            $pack = PackCode::with('outlet')->where('code', $code)->first();

            return [$this->stateOf($pack, $outlet, $participant), $pack];
        }

        // Kunci baris: dua akun yang memindai QR sama bersamaan tidak bisa sama-sama mendapatkannya.
        return DB::transaction(function () use ($code, $outlet, $participant) {
            $pack = PackCode::with('outlet')->where('code', $code)->lockForUpdate()->first();
            $state = $this->stateOf($pack, $outlet, $participant);
            if ($state === 'ok' && $pack->status === 'unused') {
                $pack->update(['status' => 'reserved', 'participant_id' => $participant->id]);
            }

            return [$state, $pack];
        });
    }

    /**
     * Pakai kode untuk klaim. Dipanggil di dalam transaksi klaim; baris kode dikunci supaya dua kiriman bersamaan dengan
     * QR yang sama tidak sama-sama lolos.
     */
    public function consume(?string $raw, Outlet $outlet, Participant $participant, Claim $claim): string
    {
        $code = self::extract($raw);
        $pack = $code ? PackCode::where('code', $code)->lockForUpdate()->first() : null;
        $state = $code ? $this->stateOf($pack, $outlet, $participant) : $this->check($raw, $outlet)[0];
        if ($state === 'ok') {
            $pack->update(['status' => 'used', 'claim_id' => $claim->id, 'participant_id' => $participant->id, 'used_at' => now()]);
        }

        return $state;
    }

    /** Klaim batal karena foto gagal disimpan: QR kembali terkunci ke pemiliknya (bukan dilepas), bisa dikirim ulang. */
    public function release(Claim $claim): void
    {
        PackCode::where('claim_id', $claim->id)->update(['status' => 'reserved', 'claim_id' => null, 'used_at' => null]);
    }

    public function record(string $result, ?Participant $participant, ?Outlet $outlet, ?string $raw, ?Claim $claim = null, ?string $deviceId = null): void
    {
        PackScan::create([
            'participant_id' => $participant?->id,
            'outlet_id' => $outlet?->id,
            'code' => self::extract($raw) ?? ($raw !== null && $raw !== '' ? mb_substr($raw, 0, 120) : null),
            'result' => $result,
            'claim_id' => $claim?->id,
            'device_id' => $deviceId,
        ]);
    }

    /** Apakah QR ini sebelumnya pernah dicoba akun lain (tanda klaim untuk diperiksa admin). */
    public function triedByOthers(?string $raw, Participant $participant): bool
    {
        $code = self::extract($raw);

        return $code !== null && PackScan::where('code', $code)->where('participant_id', '!=', $participant->id)->exists();
    }

    /**
     * Atur jumlah QR satu warung (perbaikan salah input). Lebih besar: tambah kode baru. Lebih kecil: hapus kode yang
     * belum dipindai, mulai dari yang terbaru. Tidak bisa di bawah jumlah yang sudah dipindai/dipakai.
     *
     * @return array{added: int, removed: int}
     */
    public function setOutletTotal(Outlet $outlet, int $target): array
    {
        return DB::transaction(function () use ($outlet, $target) {
            $codes = PackCode::where('outlet_id', $outlet->id)->lockForUpdate()->get(['id', 'status']);
            $locked = $codes->where('status', '!=', 'unused')->count();
            if ($target < $locked) {
                throw new \InvalidArgumentException("Minimal {$locked}: QR yang sudah dipindai atau dipakai tidak bisa dihapus.");
            }
            $diff = $target - $codes->count();
            if ($diff > 0) {
                $this->generate($outlet, $diff);

                return ['added' => $diff, 'removed' => 0];
            }
            $ids = $codes->where('status', 'unused')->sortByDesc('id')->take(-$diff)->pluck('id');
            PackCode::whereIn('id', $ids)->delete();

            return ['added' => 0, 'removed' => $ids->count()];
        });
    }

    /** Buat kode baru untuk satu warung; kembali ke nama batch. */
    public function generate(Outlet $outlet, int $count, ?string $batch = null): string
    {
        $batch ??= $outlet->code.'-'.Waktu::wib(now(), 'ymd-His');
        DB::transaction(function () use ($outlet, $count, $batch) {
            $made = [];
            while (count($made) < $count) {
                $code = self::PREFIX.$this->randomCode();
                if (! isset($made[$code]) && ! PackCode::where('code', $code)->exists()) {
                    $made[$code] = ['code' => $code, 'outlet_id' => $outlet->id, 'batch' => $batch, 'status' => 'unused', 'created_at' => now(), 'updated_at' => now()];
                }
            }
            foreach (array_chunk(array_values($made), 500) as $rows) {
                PackCode::insert($rows);
            }
        });

        return $batch;
    }

    /**
     * Warung yang klaimnya tidak wajib scan QR produk (cukup foto). Disimpan di settings: data QR tidak diubah,
     * dan warung yang tidak tercatat tetap wajib QR.
     *
     * @return list<int>
     */
    public static function optionalOutlets(): array
    {
        return array_map('intval', json_decode((string) Setting::get('pack_optional_outlets', '[]'), true) ?: []);
    }

    public static function requiredAt(Outlet $outlet): bool
    {
        return ! in_array($outlet->id, self::optionalOutlets(), true);
    }

    public static function setRequired(int $outletId, bool $required): void
    {
        $ids = array_values(array_diff(self::optionalOutlets(), [$outletId]));
        Setting::put('pack_optional_outlets', json_encode($required ? $ids : [...$ids, $outletId]));
    }

    private function stateOf(?PackCode $pack, Outlet $outlet, ?Participant $participant = null): string
    {
        return match (true) {
            ! $pack || $pack->status === 'void' => 'unknown',
            $pack->outlet_id !== $outlet->id => 'wrong_outlet',
            $pack->status === 'used' => 'used',
            // Sudah dipindai akun lain: dianggap sudah dipakai, tidak bisa dicoba lagi.
            $pack->status === 'reserved' && $pack->participant_id !== $participant?->id => 'used',
            default => 'ok',
        };
    }

    private function randomCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
