import { Head } from '@inertiajs/react';

const MESSAGES: Record<number, { title: string; text: string }> = {
    403: { title: 'Tidak punya akses', text: 'Halaman ini tidak bisa dibuka dengan akun ini.' },
    404: { title: 'Halaman tidak ditemukan', text: 'Alamatnya salah atau halamannya sudah tidak ada. Cek lagi alamatnya, atau kembali ke beranda.' },
    500: { title: 'Terjadi kesalahan', text: 'Ada masalah di server kami. Coba lagi sebentar lagi.' },
    503: { title: 'Sedang perbaikan', text: 'Kami sedang melakukan perbaikan sebentar. Coba lagi beberapa menit lagi.' },
};

/** Halaman error untuk semua peran (peserta, mitra, admin): "/" menuju beranda subdomain yang sedang dibuka. */
export default function ErrorPage({ status }: { status: number }) {
    const message = MESSAGES[status] ?? MESSAGES[500];

    return (
        <div className="bg-lime flex min-h-dvh items-center justify-center p-5">
            <Head title={message.title} />
            <main className="bg-cream w-full max-w-[420px] rounded-[2rem] p-7 text-center text-[#0b0b0b] shadow-2xl">
                <img src="/images/logo-pickme.webp" alt="PICK(ME)" className="mx-auto h-14 w-auto" />
                <p className="mt-6 text-[64px] leading-none font-extrabold tracking-tight">{status}</p>
                <h1 className="mt-2 text-[22px] font-extrabold">{message.title}</h1>
                <p className="mt-2 text-[14px] leading-relaxed">{message.text}</p>
                <div className="mt-6 grid gap-2">
                    <a href="/" className="bg-lime flex h-12 items-center justify-center rounded-full text-[14px] font-extrabold">
                        Kembali ke beranda
                    </a>
                    <button
                        type="button"
                        onClick={() => window.history.back()}
                        className="flex h-12 items-center justify-center rounded-full border-2 border-[#0b0b0b] text-[14px] font-extrabold"
                    >
                        Kembali ke halaman sebelumnya
                    </button>
                </div>
            </main>
        </div>
    );
}
