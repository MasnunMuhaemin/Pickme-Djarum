import { ExportButton, useConfirm } from '@/features/admin/ui';
import { downloadVoucherImages } from '@/features/admin/voucher-images';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { ArrowLeft, Check, Download, Hash, Image, ImageDown, Layers } from 'lucide-react';
import { useState } from 'react';

type Row = { code: string; name: string; vouchers: number; merch: number };

const STEPS: { title: string; who: string; text: string }[] = [
    { title: 'Generate isi papan', who: 'Admin', text: 'Isi board dibuat sistem saat warung ditambahkan. Kode unik tiap kotak terkunci per board.' },
    { title: 'Ekspor kode dan QR', who: 'Admin', text: 'Ekspor kode unik per board (CSV) dan QR warung, lalu serahkan ke tim cetak.' },
    { title: 'Cetak voucher', who: 'Tim', text: 'Cetak sesuai file ekspor, satu voucher per kotak. Kode tercetak di kotak KODE UNIK.' },
    { title: 'Masukkan ke plastik', who: 'Tim', text: 'Voucher masuk plastik. Merchandise kecil ikut dimasukkan sesuai kolom isi plastik.' },
    { title: 'Tempel ke papan', who: 'Tim', text: 'Plastik ditempel urut di board, sesuai posisi kotak (A1 sampai E5) di file ekspor.' },
];

function Stat({ label, value, hint, icon: Icon, tone }: { label: string; value: string | number; hint: string; icon: LucideIcon; tone: string }) {
    return (
        <div className="flex items-start justify-between gap-2 rounded-2xl bg-white p-4">
            <div>
                <p className="text-ink text-[11px] font-semibold">{label}</p>
                <p className="mt-1 text-[24px] leading-none font-extrabold">{value}</p>
                <p className="text-ink mt-1 text-[10px]">{hint}</p>
            </div>
            <span className={cn('grid size-10 place-items-center rounded-full', tone)}>
                <Icon className="size-5" />
            </span>
        </div>
    );
}

/** Cetak voucher (desain): alur cetak dan pasang, bentuk voucher, dan ekspor kode unik per papan. */
export default function CetakVoucher({ outlets, totalCodes, lastExport }: { outlets: Row[]; totalCodes: number; lastExport: string | null }) {
    // Export gambar voucher (kode di kotak putih KODE UNIK) sebagai ZIP, dibuat di browser. null = semua papan.
    const [imaging, setImaging] = useState<string | 'all' | null>(null);
    const [confirm, confirmDialog] = useConfirm();
    async function exportImages(titik: string | null) {
        setImaging(titik ?? 'all');
        try {
            await downloadVoucherImages(titik);
        } catch {
            window.alert('Gambar voucher belum bisa dibuat. Periksa koneksi, lalu coba lagi.');
        } finally {
            setImaging(null);
        }
    }
    return (
        <AdminLayout
            active="md-warung"
            title="Cetak voucher"
            subtitle="Ekspor kode unik per board untuk dicetak tim. Satu voucher = satu kotak = satu kode di kotak KODE UNIK."
        >
            <div className="-mt-2 mb-4 flex flex-wrap items-center justify-between gap-2">
                <Link
                    href={adminUrl('/master-data/warung')}
                    className="flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5 text-[12px] font-bold"
                >
                    <ArrowLeft className="size-3.5" /> Semua warung
                </Link>
                <div className="flex gap-2">
                    <Link
                        href={adminUrl('/master-data/warung/qr')}
                        className="border-ink flex h-9 items-center rounded-full border-2 bg-white px-4 text-[12px] font-extrabold"
                    >
                        Ekspor QR warung
                    </Link>
                    <ExportButton
                        href={adminUrl('/cetak-voucher/ekspor')}
                        label="Export semua kode (CSV)"
                        note="Kode unik semua board. Untuk satu warung saja, pakai Ekspor CSV di baris warungnya."
                    />
                    <button
                        data-manage
                        type="button"
                        onClick={() =>
                            confirm({
                                title: 'Tandai semua board terpasang?',
                                message:
                                    'Semua kotak di semua warung ditandai terpasang sekaligus. Pakai bila semua board sudah ditempel. Tanda per kotak tetap bisa diubah di Panduan pasang tiap warung.',
                                confirmLabel: 'Tandai semua board',
                                onConfirm: () => router.post(adminUrl('/papan-pasang-semua'), { installed: true }, { preserveScroll: true }),
                            })
                        }
                        className="border-ink flex h-9 items-center gap-1.5 rounded-full border-2 bg-white px-4 text-[12px] font-extrabold"
                    >
                        <Check className="size-4" strokeWidth={3} /> Tandai semua board terpasang
                    </button>
                    <button
                        data-manage
                        type="button"
                        disabled={imaging !== null}
                        onClick={() => exportImages(null)}
                        className="bg-lime flex h-9 items-center gap-1.5 rounded-full px-4 text-[12px] font-extrabold disabled:opacity-60"
                    >
                        <ImageDown className="size-4" /> {imaging === 'all' ? 'Menyiapkan gambar…' : 'Export semua gambar voucher (ZIP)'}
                    </button>
                </div>
            </div>

            <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                <Stat label="Kode unik siap" value={totalCodes} hint={`${outlets.length} board × 25 kotak`} icon={Hash} tone="bg-lime text-ink" />
                <Stat label="Voucher per papan" value={25} hint="satu kode per kotak" icon={Layers} tone="bg-lime-soft text-ink" />
                <Stat label="Desain kartu" value={2} hint="depan dan belakang" icon={Image} tone="bg-lime-soft text-ink" />
                <Stat label="Terakhir diekspor" value={lastExport ?? 'Belum'} hint="ekspor kode unik" icon={Download} tone="bg-lime-soft text-ink" />
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-[360px_minmax(0,1fr)]">
                <div className="space-y-4">
                    <section className="rounded-2xl bg-white p-5">
                        <h2 className="text-[14px] font-extrabold">Alur cetak dan pasang</h2>
                        <p className="text-ink text-[11px]">Lima langkah, urutannya sama untuk semua board.</p>
                        <ol className="mt-3 space-y-3">
                            {STEPS.map((step, i) => (
                                <li key={step.title} className="flex gap-3">
                                    <span
                                        className={cn(
                                            'grid size-7 shrink-0 place-items-center rounded-full text-[12px] font-extrabold',
                                            i === 0 ? 'bg-lime' : 'border-ink/20 border-2',
                                        )}
                                    >
                                        {i === 0 ? <Check className="size-4" strokeWidth={3} /> : i + 1}
                                    </span>
                                    <span>
                                        <span className="flex items-center gap-2 text-[12px] font-extrabold">
                                            {step.title}
                                            <span
                                                className={cn(
                                                    'rounded-full px-2 py-0.5 text-[9px]',
                                                    step.who === 'Admin' ? 'bg-lime-soft' : 'bg-[#fff1d6]',
                                                )}
                                            >
                                                {step.who}
                                            </span>
                                        </span>
                                        <span className="text-ink block text-[11px] leading-snug">{step.text}</span>
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </section>
                    <section className="rounded-2xl bg-white p-5">
                        <h2 className="text-[14px] font-extrabold">Bentuk voucher</h2>
                        <p className="text-ink mt-1 text-[11px] leading-relaxed">
                            Dua desain kartu, masing-masing ada depan dan belakang. Depan: gambar, logo PICK(ME), kotak KODE UNIK. Belakang: cara
                            menukar voucher.
                        </p>
                    </section>
                </div>

                <section className="rounded-2xl bg-white p-5">
                    <h2 className="text-[14px] font-extrabold">Ekspor per board</h2>
                    <p className="text-ink text-[11px]">Satu file per board: 25 baris, urut A1 sampai E5.</p>
                    <div className="mt-3 overflow-x-auto">
                        <table className="w-full min-w-[560px] text-[12px]">
                            <thead>
                                <tr className="text-ink text-left text-[11px]">
                                    <th className="py-2 font-semibold">Titik</th>
                                    <th className="py-2 font-semibold">Nama warung</th>
                                    <th className="py-2 font-semibold">Voucher · Merch</th>
                                    <th className="py-2 text-right font-semibold">File</th>
                                </tr>
                            </thead>
                            <tbody className="divide-ink/5 divide-y">
                                {outlets.map((o) => (
                                    <tr key={o.code}>
                                        <td className="py-2 font-extrabold">{o.code}</td>
                                        <td className="py-2">{o.name}</td>
                                        <td className="text-ink py-2">
                                            {o.vouchers} · {o.merch}
                                        </td>
                                        <td className="py-2 text-right">
                                            <span className="inline-flex gap-2">
                                                <Link
                                                    href={adminUrl(`/papan/${o.code}/pasang`)}
                                                    className="rounded-full bg-white px-2 py-0.5 text-[10px] font-extrabold underline"
                                                >
                                                    Panduan pasang
                                                </Link>
                                                <a
                                                    data-manage
                                                    href={adminUrl(`/cetak-voucher/ekspor?titik=${o.code}`)}
                                                    className="border-ink/20 inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold"
                                                >
                                                    <Download className="size-3" /> Ekspor CSV
                                                </a>
                                                <button
                                                    data-manage
                                                    type="button"
                                                    disabled={imaging !== null}
                                                    onClick={() => exportImages(o.code)}
                                                    className="border-ink/20 inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-[10px] font-extrabold disabled:opacity-60"
                                                >
                                                    <ImageDown className="size-3" /> {imaging === o.code ? 'Menyiapkan…' : 'Ekspor gambar'}
                                                </button>
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <p className="text-ink mt-3 text-[10px]">Kolom file: Titik, Nama warung, Benefit, Kode unik, Isi board.</p>
                </section>
            </div>
            {confirmDialog}
        </AdminLayout>
    );
}
