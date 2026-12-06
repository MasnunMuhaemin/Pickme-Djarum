import { Checkbox, PrimaryButton } from '@/features/participant/components/ui';
import ParticipantLayout from '@/layouts/participant-layout';
import { participantUrl } from '@/lib/paths';
import { Link, useForm, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { FormEvent, ReactNode, useState } from 'react';

type Consent = { version: string; body: string; accepted: boolean };

function Bullets({ items }: { items: ReactNode[] }) {
    return (
        <ul className="mt-2 space-y-2">
            {items.map((item, i) => (
                <li key={i} className="flex gap-2.5">
                    <span aria-hidden>•</span>
                    <span>{item}</span>
                </li>
            ))}
        </ul>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="mt-6">
            <h2 className="text-[16px] font-extrabold tracking-tight text-[#0b0b0b]">{title}</h2>
            <div className="mt-2 space-y-2">{children}</div>
        </section>
    );
}

function Sub({ children }: { children: ReactNode }) {
    return <h3 className="mt-3 text-[13px] font-extrabold">{children}</h3>;
}

export default function Persetujuan({ consent, guest = false }: { consent: Consent; guest?: boolean }) {
    const minAge = (usePage().props.minAge as number | undefined) ?? 18;
    const [reachedBottom, setReachedBottom] = useState(consent.accepted);
    const form = useForm({ accepted: consent.accepted, truthful: consent.accepted, optional: false });
    const back = guest ? participantUrl('/daftar') : participantUrl();

    function submit(e: FormEvent) {
        e.preventDefault();
        form.post(participantUrl('/persetujuan'), { preserveScroll: true });
    }

    return (
        <ParticipantLayout title="Persetujuan data" hideBottomNav className="bg-lime">
            {/* Tinggi dikunci ke layar di HP supaya kotak teks mengisi sisa ruang dan tombol menempel di bawah. */}
            <div className="flex h-dvh flex-col sm:h-[calc(100dvh-3rem)] md:h-auto md:flex-1">
                <div className="shrink-0 px-5 pt-4 pb-6 md:px-8">
                    {/* Tamu sudah punya tombol "Kembali ke pendaftaran", jadi chevron tidak ditampilkan. */}
                    {!guest && (
                        <Link href={back} aria-label="Kembali" className="text-lime grid size-10 place-items-center rounded-full bg-[#0b0b0b]">
                            <ChevronLeft className="size-5" strokeWidth={2.5} />
                        </Link>
                    )}
                    <h1 className="mt-4 text-[34px] leading-none font-extrabold tracking-tight text-[#0b0b0b] md:text-[44px]">Persetujuan data</h1>
                </div>

                <form
                    onSubmit={submit}
                    className="bg-cream flex min-h-0 flex-1 flex-col rounded-t-[2rem] px-5 pt-5 pb-[max(1.5rem,env(safe-area-inset-bottom))] md:px-8"
                >
                    <div
                        onScroll={(e) => {
                            const el = e.currentTarget;
                            if (el.scrollTop + el.clientHeight >= el.scrollHeight - 8) setReachedBottom(true);
                        }}
                        className="min-h-[200px] flex-1 overflow-y-auto overscroll-contain rounded-3xl bg-white p-4 text-[13px] leading-relaxed md:mx-auto md:h-[460px] md:w-full md:max-w-[720px] md:flex-none md:p-6"
                    >
                        <p>
                            Kami hanya minta data yang memang perlu supaya program ini jalan: akun, foto produk yang kamu beli, dan data untuk
                            menyerahkan benefitmu. Kami tidak minta KTP, tidak membuka galeri atau kontak HP-mu, dan tidak memakai GPS. Datamu tidak
                            kami jual. Foto produk diambil langsung dari kamera, dipakai untuk memeriksa klaim, dan tidak dipajang. Yang bisa dilihat
                            peserta lain hanya nama panggilan, jumlah cap, dan peringkatmu. Setelah program selesai, data di sistem kami hapus. Kontak
                            untuk kabar program berikutnya boleh kami simpan, dan bisa kamu hentikan kapan saja. Kamu bisa minta lihat, perbaiki, atau
                            hapus datamu kapan saja.
                        </p>
                        <p className="mt-2 font-bold">
                            Baca sampai bawah ya. Tombol Setuju dan lanjut aktif setelah teks digulir sampai bawah dan dua kotak wajib dicentang.
                        </p>

                        <Section title="1. Siapa yang mengelola datamu">
                            <p>
                                Datamu dikelola oleh tim PICK(ME), yang menjalankan program ini. Tim kami yang menentukan data apa yang diminta dan
                                untuk apa. Untuk urusan data, hubungi admin PICK(ME) lewat WhatsApp dari nomor yang kamu pakai saat daftar.
                            </p>
                        </Section>

                        <Section title="2. Data apa yang kami kumpulkan">
                            <Sub>Saat kamu daftar</Sub>
                            <Bullets
                                items={[
                                    'Nama panggilan',
                                    'Nomor WhatsApp (satu nomor untuk satu akun)',
                                    `Tanggal lahir, hanya untuk memeriksa usia. Program ini untuk usia ${minAge} tahun ke atas. Kalau usiamu belum cukup, pendaftaran ditolak dan semua yang kamu isi langsung dibuang`,
                                    'Area kos',
                                    'PIN 4 angka. PIN tidak kami simpan apa adanya, hanya bentuk acaknya, jadi tim kami pun tidak bisa membacanya',
                                ]}
                            />
                            <Sub>Saat kamu masuk</Sub>
                            <Bullets
                                items={[
                                    'Nomor WhatsApp dan PIN, jumlah percobaan salah, dan waktu terakhir masuk',
                                    'Kalau kamu lupa PIN, admin membuat PIN sementara untukmu setelah memastikan itu kamu',
                                    'Penanda sesi di HP-mu supaya kamu tidak perlu masuk berulang',
                                ]}
                            />
                            <Sub>Saat kamu klaim</Sub>
                            <Bullets
                                items={[
                                    'Titik warung yang kamu scan lewat QR warung (titik dibaca dari QR, bukan dari lokasi HP-mu)',
                                    'Foto produk dari kamera langsung, dengan cap jam, id titik, dan kode klaim. Tidak ada pilihan ambil dari galeri. Kamera hanya menyala di layar foto',
                                    'Nilai teknis foto (tingkat kecerahan dan ciri visual) untuk mendeteksi foto yang sama dipakai dua kali atau foto yang terlalu gelap',
                                    'Kode unik yang kamu masukkan, waktu klaim, status klaim, dan jumlah produk yang kamu beli',
                                    'Jumlah cap, peringkat, dan jumlah klaimmu hari ini (maksimal 2 per nomor per hari)',
                                ]}
                            />
                            <Sub>Saat kamu mendapat benefit</Sub>
                            <Bullets
                                items={[
                                    'Voucher mitra: kode, nilai, mitra tempat ditukar, waktu tukar, dan status. Kamu cukup menunjukkan kode di mitra',
                                    'Voucher digital seperti Spotify atau Netflix: kami kirim kodenya lewat WhatsApp ke nomormu',
                                    'Pulsa atau kuota: nomor HP tujuan, yang kami isi sendiri',
                                    'Token listrik: nomor meter atau ID pelanggan listrik',
                                    'Bensin tunai: kami menghubungimu lewat WhatsApp untuk mengatur pertemuan',
                                    'Merchandise, limited edition, dan produk gratis: bisa diambil atau diantar. Kalau diambil, kami mencatat kode ambil dan statusnya. Kalau diantar, kami meminta nama penerima, area, alamat lengkap, patokan, dan catatan untuk pengantar',
                                    'Mystery gift: jenis benefit yang kamu dapat, waktu muncul, dan statusnya',
                                ]}
                            />
                            <Sub>Saat kamu menukar voucher di mitra</Sub>
                            <Bullets
                                items={[
                                    'Layar mitra menampilkan nama panggilanmu, jenis voucher, nilai, dan kode',
                                    'Setelah penukaran, mitra memotret bukti dari barang yang kamu terima atau struk. Wajahmu hanya ikut terfoto kalau kamu mengizinkan. Kamu boleh menolak, dan buktinya tetap dibuat dari barang atau struk',
                                    'Foto bukti diberi cap tanggal, jam, nama mitra, kode voucher, dan nilai. Namamu tidak ada di cap itu',
                                    'Foto bukti dipakai untuk laporan dan pembayaran ke mitra',
                                ]}
                            />
                            <Sub>Yang tampil ke peserta lain</Sub>
                            <Bullets
                                items={[
                                    'Di Leaderboard: nama panggilan, jumlah cap, dan peringkatmu',
                                    'Data lain (nomor WhatsApp, tanggal lahir, area kos, foto, benefit) tidak tampil ke peserta lain',
                                ]}
                            />
                            <Sub>Peta warung dan mitra</Sub>
                            <Bullets
                                items={[
                                    'Peta hanya menampilkan lokasi warung dan mitra. Kami tidak membaca lokasi HP-mu',
                                    'Tombol "Buka di Google Maps" membuka aplikasi Google. Setelah itu data yang kamu berikan ke Google mengikuti aturan Google',
                                ]}
                            />
                            <Sub>Catatan lain</Sub>
                            <Bullets
                                items={[
                                    'Versi teks ini, waktu kamu menyetujui, dan pilihan yang kamu ambil, sebagai bukti persetujuan',
                                    'Kalau ada penyalahgunaan (misalnya foto yang sama dipakai berulang), akunmu bisa kami batasi dan nomornya kami catat',
                                    'Catatan aktivitas admin saat membuka atau mengubah data (siapa, kapan, apa)',
                                ]}
                            />
                            <Sub>Yang tidak kami minta</Sub>
                            <p>KTP, NIK, akses galeri, daftar kontak, dan lokasi GPS.</p>
                        </Section>

                        <Section title="3. Untuk apa data ini dipakai">
                            <Bullets
                                items={[
                                    'Membuat dan mengamankan akunmu, serta memeriksa usia',
                                    'Menentukan benefit untukmu dan membatasi klaim 2 per nomor per hari',
                                    'Memeriksa klaim supaya adil: mencegah foto ganda, foto gelap, atau kode yang sudah dipakai',
                                    'Mencatat cap dan peringkat, serta menampilkan Leaderboard',
                                    'Memberi mystery gift, benefit peringkat atas, dan merchandise limited edition sesuai aturan program',
                                    'Menyerahkan benefit: mengirim kode, mengisi pulsa atau kuota, mengurus token listrik dan bensin tunai, mengambil atau mengantar barang',
                                    'Menghubungimu lewat WhatsApp soal klaim dan benefitmu',
                                    'Memastikan voucher hanya ditukar sekali oleh pemiliknya, dan membayar mitra',
                                    'Menyusun laporan program',
                                    'Mengabari kamu dan mengundangmu ke acara atau program-program selanjutnya',
                                    'Menjaga keamanan sistem, menyelesaikan keluhan, dan menyimpan bukti persetujuanmu',
                                ]}
                            />
                            <p>Data tidak kami pakai untuk tujuan lain di luar daftar ini tanpa meminta persetujuanmu lagi.</p>
                        </Section>

                        <Section title="4. Siapa saja yang bisa melihat datamu">
                            <p>Datamu tidak kami jual. Data hanya sampai ke pihak berikut, sebatas yang mereka perlukan.</p>
                            <dl className="divide-ink/10 border-ink/10 mt-2 divide-y rounded-2xl border">
                                {[
                                    [
                                        'Tim admin PICK(ME)',
                                        'Semua data di bagian 2, termasuk nomor WhatsApp lengkap. Untuk menjalankan program, memeriksa klaim, dan menyerahkan atau mengantar benefit',
                                    ],
                                    ['Peserta lain', 'Nama panggilan, jumlah cap, dan peringkat. Untuk Leaderboard'],
                                    [
                                        'Mitra penukar voucher',
                                        'Kode voucher, nilai, nama panggilanmu, dan waktu tukar. Mitra tidak melihat nomor WhatsApp, tanggal lahir, area kos, atau foto klaimmu. Untuk menukar voucher dan memotret bukti',
                                    ],
                                    [
                                        'Pihak yang bekerja sama dalam program ini',
                                        'Nama panggilan, nomor WhatsApp, area kos, jumlah cap, tanggal daftar, dan data klaim per titik. Foto produk dan foto bukti tidak dibagikan. Untuk laporan program, serta menghubungimu untuk kabar program atau acara',
                                    ],
                                    [
                                        'Pengembang dan penyedia server sistem',
                                        'Data yang tersimpan di sistem, sebatas yang diperlukan. Untuk menjalankan website',
                                    ],
                                    ['Penyedia layanan token listrik', 'Nomor meter atau ID pelanggan, dan nilai. Untuk memproses token listrik'],
                                    ['WhatsApp', 'Nomor WhatsApp dan isi pesan. Untuk mengirim kode dan kabar benefit'],
                                    [
                                        'Google (Google Maps)',
                                        'Hanya bila kamu menekan "Buka di Google Maps". Kami tidak mengirim datamu ke Google. Untuk membuka petunjuk arah',
                                    ],
                                    ['Pihak berwenang', 'Data yang diminta secara sah, bila diwajibkan hukum'],
                                ].map(([who, what]) => (
                                    <div key={who} className="p-3">
                                        <dt className="font-extrabold">{who}</dt>
                                        <dd className="mt-0.5">{what}</dd>
                                    </div>
                                ))}
                            </dl>
                            <p>
                                Kamu bisa minta berhenti dihubungi oleh pihak yang bekerja sama kapan saja lewat admin. Kamu tetap bisa ikut program
                                dan akunmu tidak terpengaruh.
                            </p>
                        </Section>

                        <Section title="5. Pemeriksaan klaim">
                            <p>
                                Sistem memeriksa klaim secara otomatis: batas klaim harian, kode unik, kecerahan foto, dan kemiripan dengan foto lain.
                            </p>
                            <Bullets
                                items={[
                                    'Klaim yang lolos langsung disetujui',
                                    'Klaim yang ditandai diperiksa admin. Admin menyetujui atau menolak, dan wajib menulis alasan kalau menolak',
                                    'Kalau kamu keberatan dengan hasil pemeriksaan, hubungi admin. Klaim yang ditandai selalu diputuskan oleh manusia, bukan hanya oleh sistem',
                                ]}
                            />
                        </Section>

                        <Section title="6. Berapa lama datamu disimpan">
                            <Bullets
                                items={[
                                    'Data pendaftar yang belum cukup umur tidak disimpan. Langsung dibuang saat ditolak',
                                    'Semua data lain di sistem PICK(ME) (akun, foto produk, foto bukti, alamat, riwayat klaim, cap, peringkat, dan catatan persetujuan) disimpan sampai program selesai, lalu kami hapus paling lambat 30 hari setelahnya',
                                    'Pengecualian: nama panggilan dan nomor WhatsAppmu boleh kami simpan untuk mengabari program-program selanjutnya, sampai kamu minta berhenti',
                                    'Kalau kamu menghapus akun atau menarik persetujuan sebelum program selesai, datamu kami proses sesuai bagian 7',
                                ]}
                            />
                        </Section>

                        <Section title="7. Hak kamu atas datamu">
                            <p>Sesuai UU No. 27 Tahun 2022 tentang Pelindungan Data Pribadi, kamu berhak:</p>
                            <Bullets
                                items={[
                                    'Mendapat informasi tentang siapa yang meminta datamu, untuk apa, dan siapa yang bertanggung jawab',
                                    'Melihat dan meminta salinan datamu',
                                    'Memperbaiki atau melengkapi data yang keliru atau kurang',
                                    'Menarik persetujuan kapan saja. Penarikan berlaku ke depan. Kalau yang kamu tarik adalah persetujuan wajib, akunmu tidak bisa dipakai untuk klaim lagi',
                                    'Meminta datamu dihapus atau dimusnahkan, dan meminta pemrosesannya diakhiri',
                                    'Menunda atau membatasi pemakaian datamu',
                                    'Menyatakan keberatan atas keputusan yang diambil hanya oleh sistem',
                                    'Meminta datamu dipindahkan ke pihak lain, sebatas yang diatur UU',
                                    'Mengajukan gugatan dan menuntut ganti rugi bila hakmu dilanggar',
                                ]}
                            />
                            <p>
                                Cara menggunakannya: hubungi admin PICK(ME) lewat WhatsApp dari nomor yang terdaftar supaya kami yakin itu kamu. Kami
                                menjawab paling lambat 3x24 jam sejak permintaanmu kami terima. Kalau ada data yang harus tetap kami simpan karena
                                hukum mewajibkan, kami beri tahu alasannya. Kalau kamu merasa hakmu belum terpenuhi, kamu juga bisa mengadu ke lembaga
                                yang berwenang.
                            </p>
                        </Section>

                        <Section title="8. Bagaimana kami menjaga datamu">
                            <Bullets
                                items={[
                                    'Data dienkripsi saat dikirim dan saat disimpan, dan dicadangkan (backup) secara berkala',
                                    'PIN disimpan dalam bentuk acak (hash), bukan teks asli',
                                    'Hanya admin PICK(ME) yang bisa membuka data pribadimu, dan setiap aksi admin tercatat atas nama akunnya',
                                    'Mitra hanya melihat data yang disebut di bagian 4',
                                    'Foto produk dan foto bukti hanya bisa dilihat akun yang berhak',
                                    'Data diekspor hanya oleh admin',
                                    'Kalau terjadi kebocoran yang berdampak padamu, kami memberi tahu kamu lewat WhatsApp paling lambat 3x24 jam sejak kami mengetahuinya',
                                ]}
                            />
                        </Section>

                        <Section title="9. Perubahan teks ini">
                            <p>
                                Kalau isi teks ini berubah, kamu akan diminta menyetujui versi baru sebelum bisa klaim lagi. Versi lama yang pernah
                                kamu setujui tetap tercatat. Versi teks: {consent.version}.
                            </p>
                        </Section>

                        <Section title="10. Persetujuanmu">
                            {guest ? (
                                <p>Persetujuan dicentang setelah kamu mendaftar.</p>
                            ) : (
                                <>
                                    <p className="font-bold">Wajib (tanpa ini kamu tidak bisa klaim):</p>
                                    <Checkbox checked={form.data.accepted} onChange={(v) => form.setData('accepted', v)}>
                                        Saya sudah membaca teks ini dan setuju datanya dikumpulkan, dipakai, dan dibagikan sesuai bagian 2 sampai 6,
                                        termasuk foto produk saya diperiksa otomatis dan oleh admin, nama panggilan, cap, dan peringkat saya tampil di
                                        Leaderboard, serta saya dihubungi untuk kabar program atau acara.
                                    </Checkbox>
                                    <Checkbox checked={form.data.truthful} onChange={(v) => form.setData('truthful', v)}>
                                        Saya menyatakan data yang saya isi benar dan usia saya {minAge} tahun ke atas.
                                    </Checkbox>
                                    <p className="mt-3 font-bold">Opsional (boleh dikosongkan):</p>
                                    <Checkbox checked={form.data.optional} onChange={(v) => form.setData('optional', v)}>
                                        Saya mau diundang ke grup WhatsApp PICK(ME) untuk kabar benefit dan acara.
                                    </Checkbox>
                                </>
                            )}
                        </Section>
                    </div>

                    <div className="shrink-0 md:mx-auto md:w-full md:max-w-[720px]">
                        {guest ? (
                            <>
                                <p className="text-ink-soft mt-3 text-[11px] leading-relaxed sm:text-[12px]">Persetujuan dicentang di form daftar.</p>
                                <PrimaryButton
                                    href={back}
                                    className="mt-3 h-11 text-[13px] font-extrabold sm:h-12 sm:text-sm md:ml-auto md:w-auto md:min-w-[240px] md:px-8"
                                >
                                    Kembali ke pendaftaran
                                </PrimaryButton>
                            </>
                        ) : (
                            <>
                                <p className="text-ink-soft mt-3 text-[11px] leading-relaxed sm:text-[12px]">
                                    Gulir teks sampai bawah, lalu centang dua persetujuan wajib. Tombol aktif setelah itu.
                                </p>
                                <PrimaryButton
                                    type="submit"
                                    disabled={!reachedBottom || !form.data.accepted || !form.data.truthful || form.processing}
                                    className="mt-3 h-11 text-[13px] font-extrabold sm:h-12 sm:text-sm md:ml-auto md:w-auto md:min-w-[240px] md:px-8"
                                >
                                    {form.processing ? 'Menyimpan...' : 'Setuju dan lanjut'}
                                </PrimaryButton>
                                {form.errors.accepted && <span className="text-danger mt-1 block text-[11px]">{form.errors.accepted}</span>}
                            </>
                        )}
                    </div>
                </form>
            </div>
        </ParticipantLayout>
    );
}
