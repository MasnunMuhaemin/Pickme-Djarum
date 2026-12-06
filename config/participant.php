<?php

/*
 * Parameter program peserta (PRD bagian 3). Semua angka bisa diubah lewat .env tanpa mengubah kode.
 */
return [
    'min_age' => (int) env('PARTICIPANT_MIN_AGE', 18),

    // Penahanan slot yang ditunjuk (PRD bagian 18, usulan 30 menit).
    'slot_hold_minutes' => (int) env('SLOT_HOLD_MINUTES', 30),

    'consent_version' => '1.1-2026-12-04',
    'consent_body' => 'Data peserta dipakai untuk menjalankan program, memeriksa bukti pembelian, menentukan benefit, dan mengirim benefit ke nomor tujuan atau alamat. Data tidak dijual. Admin Si Pemburu dan warung terkait dapat melihat klaim untuk pemeriksaan. Peserta dapat meminta penghapusan data dengan menghubungi admin.',

    // Nilai hadiah (rupiah) yang ditampilkan di halaman Hadiahku.
    'prize_values' => [
        'voucher' => (int) env('PRIZE_VALUE_VOUCHER', 30000),
        'token' => (int) env('PRIZE_VALUE_TOKEN', 20000),
        'bensin' => (int) env('PRIZE_VALUE_BENSIN', 30000),
    ],

    // Enam tanda yang memasukkan klaim ke antrean admin (PRD bagian 18).
    'flags' => [
        'first_photo' => (bool) env('FLAG_FIRST_PHOTO', true),
        'random_sample_percent' => (int) env('FLAG_RANDOM_SAMPLE_PERCENT', 10),
        // Hash saat ini dHash 64 bit; ambang harus diuji dengan foto nyata (PRD 2.6).
        'similar_photo_max_distance' => (int) env('FLAG_SIMILAR_PHOTO_DISTANCE', 4),
        'dark_photo_brightness' => (int) env('BRIGHTNESS_THRESHOLD', 45),
        'late_code_minutes' => (int) env('FLAG_LATE_CODE_MINUTES', 30),
        // Selisih jam server saat kamera dibuka dengan saat foto diterima (PRD FR-35).
        'photo_delay_minutes' => (int) env('FLAG_PHOTO_DELAY_MINUTES', 10),
    ],
    'brightness_threshold' => (int) env('BRIGHTNESS_THRESHOLD', 45),

    // Pembatasan login PIN dan pendaftaran per IP (PRD 2.1 dan 2.4).
    'login_max_attempts' => (int) env('LOGIN_MAX_ATTEMPTS', 5),
    'login_lock_minutes' => (int) env('LOGIN_LOCK_MINUTES', 15),
    'register_per_ip_per_day' => (int) env('REGISTER_PER_IP_PER_DAY', 3),

    // Batas klaim per nomor per hari (PRD FR batas klaim harian). Klaim yang ditolak tidak dihitung. 0 = tanpa batas.
    'daily_claim_limit' => (int) env('DAILY_CLAIM_LIMIT', 2),
    // Saklar batas klaim harian: 0 = batas tidak berlaku, angka batas di atas tetap tersimpan.
    'daily_claim_limit_enabled' => (int) env('DAILY_CLAIM_LIMIT_ENABLED', 1),

    // Masa berlaku voucher sejak dikirim, dihitung dari sent_at (jika ada) atau created_at. 0 = tanpa kadaluarsa.
    'voucher_expiry_days' => (int) env('VOUCHER_EXPIRY_DAYS', 0),

    // Mystery gift di cap ke-5: peluang voucher (persen), sisanya 1 bungkus gratis.
    'mystery_voucher_chance' => (int) env('MYSTERY_VOUCHER_CHANCE', 50),

    // Nomor tujuan ditolak sebanyak ini: status perlu bantuan admin.
    'destination_max_failures' => (int) env('DESTINATION_MAX_FAILURES', 3),

    // Nomor WhatsApp admin untuk tombol "Hubungi admin" (format internasional tanpa +, mis. 62812xxxx).
    'admin_whatsapp' => env('ADMIN_WHATSAPP'),

    // Tautan grup WhatsApp untuk kartu "Mau dapat update?" di halaman Kartu. Kosong: kartu disembunyikan.
    'whatsapp_group_url' => env('WHATSAPP_GROUP_URL'),

    // Titik kampus di Peta peserta.
    'campus' => ['name' => 'Telkom University', 'short' => 'TU', 'lat' => -6.9733, 'lng' => 107.6301],
    // Pita waktu tempuh kos ke kampus (form daftar). Pilihan tetap; dipakai CMS Peta > Sebaran peserta.
    'travel_bands' => [
        'lt5' => 'Di bawah 5 menit',
        '5_10' => '5 sampai 10 menit',
        '10_20' => '10 sampai 20 menit',
        'gt20' => 'Di atas 20 menit',
    ],
    // Lokasi kos dari GPS hanya disimpan bila di dalam kotak wilayah ini dan cukup akurat.
    'kos_bounds' => ['lat_min' => -7.2, 'lat_max' => -6.7, 'lng_min' => 107.4, 'lng_max' => 107.9],
    'kos_max_accuracy_m' => 200,
];
