<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Zona aplikasi tetap UTC tanpa ubah .env. Waktu yang terlihat pengguna ditampilkan dalam WIB, dan batas
 * hari/pekan operasional dihitung dari WIB lalu dikonversi ke UTC saat dibandingkan dengan kolom tersimpan.
 */
class Waktu
{
    public const TZ = 'Asia/Jakarta';

    /** Waktu tersimpan (UTC) dalam WIB. */
    public static function wib(?CarbonInterface $at, string $format = 'd/m/Y H:i'): ?string
    {
        return $at?->copy()->setTimezone(self::TZ)->format($format);
    }

    /** Awal hari ini WIB, dalam UTC, untuk query ke kolom waktu tersimpan. */
    public static function startOfToday(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ)->startOfDay()->utc();
    }

    /** Awal pekan (Senin) WIB yang memuat waktu ini. Hasilnya tetap WIB untuk tanggal pekan; query memakai ->utc(). */
    public static function startOfWeek(?CarbonInterface $at = null): CarbonImmutable
    {
        $base = $at ? CarbonImmutable::instance($at) : CarbonImmutable::now(self::TZ);

        return $base->setTimezone(self::TZ)->startOfWeek(CarbonInterface::MONDAY);
    }

    /** Tanggal kalender WIB (YYYY-MM-DD) menjadi awal hari UTC. */
    public static function dayStart(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TZ)->startOfDay()->utc();
    }

    /** Tanggal kalender WIB (YYYY-MM-DD) menjadi akhir hari UTC. */
    public static function dayEnd(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, self::TZ)->endOfDay()->utc();
    }
}
