<?php

namespace App\Support;

use App\Models\Setting;

/**
 * Teks pesan WhatsApp ke peserta yang bisa diubah admin di CMS Pengaturan. Penanda seperti {nama} diganti saat
 * tombol WhatsApp dibuat. Kosong = memakai teks bawaan.
 */
class WaTemplates
{
    /** @return array<string, array{label: string, tags: list<string>, default: string}> */
    public static function all(): array
    {
        return [
            'voucher_dispatch' => [
                'label' => 'Kirim voucher mitra',
                'tags' => ['nama', 'jenis', 'nilai', 'mitra', 'kode'],
                'default' => "Halo {nama}, ini voucher PICK(ME) kamu: {jenis} {nilai} di {mitra}.\nKode voucher: {kode}\nTunjukkan kode ini di {mitra}.",
            ],
            'prize_general' => [
                'label' => 'Pemenuhan benefit (top up, token)',
                'tags' => ['nama'],
                'default' => 'Halo, ini admin PICKME soal benefit kamu.',
            ],
            'fuel' => [
                'label' => 'Bensin tunai siap diserahkan',
                'tags' => ['nama'],
                'default' => 'Halo, benefit bensin tunai PICKME kamu siap diserahkan. Kapan bisa ditemui?',
            ],
            'help' => [
                'label' => 'Nomor tujuan belum berhasil (perlu bantuan)',
                'tags' => ['nama'],
                'default' => 'Halo, nomor tujuan benefit PICKME kamu belum berhasil diproses. Boleh kirim nomor yang benar?',
            ],
            'goods' => [
                'label' => 'Pengiriman barang',
                'tags' => ['nama'],
                'default' => 'Halo, ini admin PICKME soal pengiriman benefitmu.',
            ],
            'mystery_code' => [
                'label' => 'Kode mystery gift',
                'tags' => ['nama', 'hadiah', 'kode'],
                'default' => 'Halo {nama}, ini kode mystery gift {hadiah} kamu: {kode}',
            ],
            'pin_reset' => [
                'label' => 'PIN sementara peserta',
                'tags' => ['nama', 'pin'],
                'default' => 'Halo {nama}, PIN sementara PICKME kamu: {pin}. Masuk pakai nomor WhatsApp ini dan PIN tersebut, lalu ganti PIN di Profil. Jangan bagikan PIN ke siapa pun.',
            ],
        ];
    }

    public static function text(string $key): string
    {
        $saved = trim((string) Setting::get("wa_template.{$key}", ''));

        return $saved !== '' ? $saved : self::all()[$key]['default'];
    }

    /** @param  array<string, string|int|null>  $values */
    public static function render(string $key, array $values = []): string
    {
        $text = self::text($key);
        foreach ($values as $tag => $value) {
            $text = str_replace('{'.$tag.'}', (string) $value, $text);
        }

        return $text;
    }
}
