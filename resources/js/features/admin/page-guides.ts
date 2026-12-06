/**
 * Panduan singkat per halaman admin, ditampilkan layout di bawah judul. Kunci = nama komponen Inertia (admin/...).
 * `purpose`: untuk apa halaman ini. `steps`: hal yang biasa dilakukan admin di sini, berurutan.
 */
export type PageGuide = { purpose: string; steps: string[] };

export const PAGE_GUIDES: Record<string, PageGuide> = {
    'admin/beranda': {
        purpose: 'Ringkasan program: benefit terpakai, status klaim, antrean yang perlu dikerjakan, dan klaim terbaru.',
        steps: [
            'Pilih periode (hari ini, 7 hari, 30 hari, semua, atau rentang tanggal) untuk mengubah semua angka.',
            'Klik status klaim, warung teratas, atau kode klaim terbaru untuk membuka datanya.',
            'Klik kartu antrean untuk langsung mengerjakan pemenuhan yang menunggu.',
        ],
    },
    'admin/antrean-foto': {
        purpose: 'Foto produk dari setiap klaim. Klaim langsung berhasil saat kode benar; halaman ini untuk memeriksa, bukan menyetujui.',
        steps: [
            'Pilih klaim di kiri untuk melihat foto, peserta, benefit, dan penukarannya.',
            'Perhatikan tanda (foto mirip, gelap, atau terlambat input kode) sebagai bahan pemeriksaan.',
            'Klik kode klaim atau nama peserta untuk membuka detailnya.',
        ],
    },
    'admin/semua-klaim': {
        purpose: 'Semua klaim dan voucher dalam satu tabel: peserta, warung, benefit, penukaran di mitra, dan foto bukti.',
        steps: [
            'Pilih mitra di filter untuk melihat semua penukaran satu mitra beserta foto bukti tukarnya.',
            'Kolom Tanda menunjukkan klaim yang perlu diperiksa (mis. foto mirip).',
            'Nama peserta, warung, dan mitra di tabel bisa diklik ke datanya masing-masing.',
        ],
    },
    'admin/klaim-detail': {
        purpose: 'Satu klaim secara lengkap: data klaim, benefit, penukaran di mitra, foto bukti tukar, dan foto produk.',
        steps: [
            'Cek mitra penukar, waktu tukar, dan foto bukti bila ada keluhan penukaran.',
            'Klik nama peserta, warung, atau mitra untuk membuka datanya masing-masing.',
            'Kembali ke Semua klaim lewat tautan di atas.',
        ],
    },
    'admin/pemenuhan': {
        purpose: 'Benefit yang dikerjakan admin: top up pulsa/kuota, token listrik, bensin tunai, merchandise, dan bantuan nomor.',
        steps: [
            'Pilih tab jenis benefit, lalu pilih item di kiri untuk melihat detail dan aksinya.',
            'Kerjakan sesuai tombol di kanan (mis. tandai sudah di-top up atau isi nomor referensi token).',
            'Item yang selesai pindah ke Riwayat, lengkap dengan siapa dan kapan memproses. Gunakan untuk mengecek kesalahan.',
        ],
    },
    'admin/kirim-voucher': {
        purpose: 'Voucher mitra yang dikirim ke peserta lewat WhatsApp.',
        steps: [
            'Klik Kirim WhatsApp: pesan berisi kode terbuka, status langsung tercatat terkirim.',
            'Untuk banyak voucher sekaligus, centang lalu klik Tandai terkirim.',
            'Tab Sudah dikirim berisi riwayat yang sudah terkirim.',
        ],
    },
    'admin/papan': {
        purpose: 'Board tiap warung: berapa kotak sudah diambil dan sisanya.',
        steps: [
            'Pilih warung untuk melihat ringkasan board-nya.',
            'Buka detail board untuk melihat isi 25 kotak dan siapa yang mengambil.',
            'Jeda warung bila board bermasalah; peserta diarahkan ke warung lain.',
        ],
    },
    'admin/papan-detail': {
        purpose: 'Isi 25 kotak satu board: benefit, kode, pengambil, dan statusnya.',
        steps: [
            'Klik kotak untuk melihat kode, benefit, peserta pengambil, dan status voucher.',
            'Klik nama pengambil atau Lihat detail klaim untuk membuka datanya.',
            'Gunakan Panduan pasang dan Cetak untuk menyiapkan board fisik.',
        ],
    },
    'admin/pasang-papan': {
        purpose: 'Panduan memasang voucher di board fisik, urut dari A1 sampai E5.',
        steps: [
            'Pasang plastik sesuai posisi yang ditandai, lalu klik Tandai terpasang.',
            'Ketuk kotak yang sudah terpasang untuk membatalkan tandanya bila keliru.',
        ],
    },
    'admin/cetak-voucher': {
        purpose: 'Alur cetak dan pasang voucher di board, serta export kode unik per board.',
        steps: [
            'Export semua kode, atau per warung lewat tombol di baris warungnya.',
            'Serahkan file ke tim cetak; satu voucher per benefit.',
            'Pasang sesuai posisi di file, lalu tandai lewat Panduan pasang.',
        ],
    },
    'admin/generator': {
        purpose: 'Membuat isi semua board dan kode unik sekali di awal program. Setelah dijalankan, generator terkunci.',
        steps: [
            'Pastikan area, warung, dan jenis voucher di Master data sudah benar.',
            'Cek pratinjau dan pemeriksaan (jumlah cocok, QR teruji), lalu jalankan.',
            'Warung baru setelah generator terkunci diisi lewat tombol isi board kosong.',
            'Jenis voucher baru setelah terkunci: klik Bagikan ke board. Dibagi merata ke semua warung, jenis lain tetap ada dan jumlahnya dikurangi otomatis; cetak ulang board yang disebutkan.',
        ],
    },
    'admin/isi-papan': {
        purpose: 'Jumlah tiap jenis benefit yang dibagi generator ke semua board. Total harus sama dengan jumlah board × 25.',
        steps: [
            'Ubah jumlah merchandise dan limited edition; voucher mengikuti kuantitas di Jenis voucher.',
            'Perhatikan selisih: bila stok voucher kurang dari kotak, sesuaikan kuantitas di Jenis voucher.',
        ],
    },
    'admin/pembayaran': {
        purpose: 'Rekap penukaran voucher per mitra per minggu (Senin sampai Minggu) dan status pembayarannya.',
        steps: [
            'Pilih minggu lalu atau minggu ini, lalu pilih mitra di kiri.',
            'Tandai dibayar dengan tanggal dan bukti transfer; koreksi nominal wajib beralasan.',
            'Riwayat mingguan di kanan berisi semua minggu mitra itu; tautan di atasnya membuka semua penukarannya.',
        ],
    },
    'admin/master-mitra': {
        purpose: 'Akun mitra penukar voucher dan akun PIN tiap warung.',
        steps: [
            'Tab Mitra untuk toko mitra voucher dan pulsa; tab Akun warung untuk PIN warung.',
            'Tambah akun warung agar voucher warung bisa ditukar; voucher lama warung itu ikut terhubung.',
            'Buat atau reset PIN; PIN hanya tampil sekali. Arsipkan mitra yang berhenti.',
        ],
    },
    'admin/pengguna': {
        purpose: 'Akun admin panel dan data peserta program.',
        steps: [
            'Tab Peserta: semua peserta terdaftar; aksi seperti blokir atau ganti nomor ada di halaman detail peserta.',
            'Tab Admin: kelola akun dan peran (super admin, admin, viewer) dan menu yang boleh dibuka tiap akun; hanya super admin yang bisa mengubah.',
            'Peserta mendaftar sendiri lewat webapp, jadi tidak ditambahkan dari sini.',
        ],
    },
    'admin/peserta-detail': {
        purpose: 'Satu peserta secara lengkap: data diri, ringkasan, aksi admin, dan seluruh riwayat klaim.',
        steps: [
            'Lihat riwayat klaim, benefit, status penukaran, dan foto bukti tukar dari mitra.',
            'Gunakan aksi di kanan: ubah data, ganti nomor WA, PIN sementara, lepas perangkat, atau blokir.',
            'Anonimkan hanya bila peserta meminta datanya dihapus; klaim tetap tercatat tanpa identitas.',
            'Kartu Perangkat menunjukkan akun lain yang memakai HP yang sama; label Yakin perlu diperiksa, Mirip bisa HP model sama.',
        ],
    },
    'admin/peringkat': {
        purpose: 'Peringkat peserta berdasarkan cap dari klaim yang berhasil, total program dan minggu ini.',
        steps: ['Klik nama peserta untuk membuka detailnya.', 'Tutup peringkat sebelum Laga Kosan dimulai untuk mengunci pemenang.'],
    },
    'admin/mystery-gift': {
        purpose: 'Benefit kejutan di cap ke-5: siapa yang bisa dapat, daftar benefit, dan pengirimannya.',
        steps: [
            'Atur aktif/nonaktif, peluang, dan siapa yang bisa dapat (semua atau daftar izin).',
            'Kelola daftar benefit dan stoknya. Benefit yang sudah pernah diberikan cukup dinonaktifkan.',
            'Kirim kode atau tandai top up/produk selesai untuk peserta yang mendapat benefit.',
        ],
    },
    'admin/master-warung': {
        purpose: 'Semua warung titik: pemilik, WA, area, koordinat, isi board, QR, akun, dan status.',
        steps: [
            'Ubah, jeda, lanjutkan, atau arsipkan warung lewat kolom Aksi.',
            'Kolom Akun menunjukkan apakah warung sudah punya akun PIN; tanpa akun, voucher warung belum bisa ditukar.',
            'Warung terarsip tidak menerima klaim dan tidak ikut dihitung di Beranda.',
        ],
    },
    'admin/qr-bungkus': {
        purpose: 'QR di produk. Peserta wajib memindai QR ini saat foto produk; tiap QR hanya berlaku di warungnya dan sekali pakai.',
        steps: [
            'Buat QR per warung sesuai jumlah produk, lalu klik Unduh QR (satu warung) atau Unduh QR semua warung untuk dicetak dan ditempel di produk.',
            'Pantau QR terpakai dan sisa per warung; warung yang habis perlu dibuatkan QR baru.',
            'Periksa Percobaan gagal dan kolom Dicoba akun lain: tanda produk difoto atau dibagikan.',
            'Salah input? Klik Ubah di baris warung (jumlah benar, pindah sisa, hapus sisa), atau klik kode untuk memperbaiki satu QR.',
        ],
    },
    'admin/qr-bungkus-detail': {
        purpose: 'Satu QR produk: gambar QR, status, peserta dan klaim yang memakainya, serta riwayat setiap pemindaian.',
        steps: [
            'Unduh QR untuk mencetak ulang satu stiker yang rusak.',
            'Salah warung? Pindahkan ke warung yang benar. Salah buat? Hapus. Hanya untuk QR yang belum dipindai.',
            'Riwayat pemindaian menunjukkan siapa yang mencoba QR ini dan hasilnya.',
        ],
    },
    'admin/qr-warung': {
        purpose: 'QR tiap warung untuk dipasang di board.',
        steps: ['Unduh QR satu per satu atau semua sekaligus.', 'Cetak lembar QR untuk ditempel di warung.'],
    },
    'admin/peta': {
        purpose: 'Sebaran warung dan mitra, serta jumlah peserta per area kos (lingkaran area).',
        steps: [
            'Pilih titik untuk melihat detail dan membuka Google Maps.',
            'Titik tengah dan radius lingkaran area diatur di Master data > Area.',
            'Export agregat berisi jumlah peserta per area dan warung, bukan data per peserta.',
        ],
    },
    'admin/master-data': {
        purpose: 'Urutan menyiapkan program: area kos, warung, jenis voucher, mitra, sampai generator dan QR.',
        steps: ['Kerjakan berurutan dari langkah pertama.', 'Klik tiap langkah untuk membuka halamannya.'],
    },
    'admin/master-area': {
        purpose: 'Area kos yang dicakup warung dan area antar barang.',
        steps: [
            'Tambah, ubah nama, atau atur titik peta area.',
            'Nonaktifkan area yang tidak dipakai; area nonaktif hilang dari pilihan pendaftaran peserta.',
            'Hapus hanya bisa untuk area yang belum dipakai.',
        ],
    },
    'admin/master-voucher': {
        purpose: 'Jenis voucher yang masuk ke board: nama, mitra penukar, nilai, jumlah, dan cara pemenuhannya.',
        steps: [
            'Tambah atau ubah jenis voucher; jumlah menentukan stok voucher di Isi board.',
            'Pilih mitra penukar agar voucher hanya bisa ditukar di mitra itu.',
            'Kolom Di board menunjukkan apakah jenis sudah masuk board. Bila belum, bagikan lewat Generator > Bagikan ke board.',
        ],
    },
    'admin/pengaturan': {
        purpose: 'Parameter program dan tombol darurat. Setiap perubahan tercatat di log.',
        steps: [
            'Ubah nilai parameter (mis. batas klaim harian dan saklarnya), lalu klik Simpan perubahan.',
            'Gunakan tombol darurat untuk menjeda satu warung atau seluruh program, dengan alasan.',
            'Benefit yang bisa didapat peserta: pilih Semua benefit, atau centang benefit tertentu (mis. hanya voucher galon) untuk semua warung.',
        ],
    },
    'admin/log': {
        purpose: 'Catatan semua aksi: siapa, kapan, dan apa yang dilakukan, termasuk setiap export.',
        steps: [
            'Cari nama pelaku, aksi, peserta, atau kode klaim.',
            'Export CSV mengikuti pencarian; pilih beberapa baris untuk mengekspor yang terpilih saja.',
        ],
    },
};
