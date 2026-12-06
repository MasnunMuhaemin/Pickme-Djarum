import { QrImage, downloadQr } from '@/features/admin/qr';
import { Btn, Chip, FieldError, SelectInput, Table, Td, useConfirm } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Download } from 'lucide-react';

type Pack = {
    id: number;
    code: string;
    outlet_id: number;
    outlet: string;
    batch: string;
    status: 'unused' | 'reserved' | 'used' | 'void';
    participant_id: number | null;
    participant: string | null;
    claim_id: number | null;
    claim: string | null;
    used_at: string | null;
    created: string | null;
    editable: boolean;
};
type Scan = {
    id: number;
    at: string | null;
    result: string;
    ok: boolean;
    outlet: string | null;
    participant_id: number | null;
    participant: string | null;
    claim_id: number | null;
};
type Outlet = { id: number; code: string; name: string };

const STATUS: Record<Pack['status'], { label: string; tone?: 'green' | 'yellow' | 'red' }> = {
    unused: { label: 'Belum dipakai' },
    reserved: { label: 'Sudah dipindai', tone: 'yellow' },
    used: { label: 'Sudah dipakai', tone: 'green' },
    void: { label: 'Nonaktif', tone: 'red' },
};

/** Detail satu QR bungkus: gambar QR, status, pemakai, riwayat pemindaian, dan perbaikan salah input. */
export default function QrBungkusDetail({ pack, scans, outlets }: { pack: Pack; scans: Scan[]; outlets: Outlet[] }) {
    const move = useForm({ outlet_id: '' });
    const [confirm, confirmDialog] = useConfirm();
    const errors = usePage().props.errors as Record<string, string>;
    const status = STATUS[pack.status];

    const facts: [string, React.ReactNode][] = [
        [
            'Kode QR',
            <span key="c" className="font-mono">
                {pack.code}
            </span>,
        ],
        ['Warung', pack.outlet],
        [
            'Batch',
            <span key="b" className="font-mono">
                {pack.batch}
            </span>,
        ],
        ['Dibuat', pack.created ?? '-'],
        [
            'Peserta',
            pack.participant_id ? (
                <Link key="p" href={adminUrl(`/pengguna/peserta/${pack.participant_id}`)} className="hover:underline">
                    {pack.participant}
                </Link>
            ) : (
                '-'
            ),
        ],
        [
            'Klaim',
            pack.claim_id ? (
                <Link key="k" href={adminUrl(`/semua-klaim/${pack.claim_id}`)} className="hover:underline">
                    {pack.claim}
                </Link>
            ) : (
                '-'
            ),
        ],
        ['Dipakai', pack.used_at ?? '-'],
    ];

    return (
        <AdminLayout active="qr-bungkus" title={`QR ${pack.code}`} subtitle="Detail QR produk">
            <Link href={adminUrl('/qr-bungkus')} className="text-ink inline-flex items-center gap-1.5 text-[12px] font-bold hover:underline">
                <ArrowLeft className="size-3.5" />
                Kembali ke QR produk
            </Link>
            {errors.pack && <p className="mt-3 rounded-lg bg-[#fde0dc] px-3 py-2 text-[12px] font-semibold text-[#b42318]">{errors.pack}</p>}

            <div className="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-[280px_minmax(0,1fr)_320px]">
                <section className="rounded-2xl bg-white p-5 text-center">
                    <QrImage value={pack.code} className="mx-auto aspect-square w-full max-w-[220px]" />
                    <p className="mt-2 font-mono text-[13px] font-extrabold">{pack.code}</p>
                    <Btn
                        variant="outline"
                        className="mt-3 w-full justify-center"
                        onClick={() => downloadQr(pack.code, pack.code, [pack.outlet, pack.code])}
                    >
                        <Download className="size-3.5" /> Unduh QR
                    </Btn>
                    <p className="text-ink mt-2 text-[11px]">Untuk mencetak ulang satu stiker yang rusak. Isinya sama, tetap sekali pakai.</p>
                </section>

                <section className="rounded-2xl bg-white p-5">
                    <div className="flex items-center justify-between gap-2">
                        <h3 className="text-[13px] font-extrabold">Data QR</h3>
                        <Chip tone={status.tone}>{status.label}</Chip>
                    </div>
                    <dl className="mt-2 text-[12px]">
                        {facts.map(([label, value]) => (
                            <div key={label} className="border-ink/5 flex justify-between gap-3 border-b py-2 last:border-b-0">
                                <dt className="text-ink">{label}</dt>
                                <dd className="text-right font-bold">{value}</dd>
                            </div>
                        ))}
                    </dl>
                </section>

                <section className="h-fit rounded-2xl bg-white p-5">
                    <h3 className="text-[13px] font-extrabold">Perbaiki salah input</h3>
                    {pack.editable ? (
                        <div data-manage className="mt-2 space-y-3">
                            <label className="block text-[11px] font-bold">
                                Pindahkan ke warung
                                <SelectInput
                                    value={move.data.outlet_id}
                                    onChange={(v) => move.setData('outlet_id', v)}
                                    placeholder="Pilih warung"
                                    options={outlets
                                        .filter((o) => o.id !== pack.outlet_id)
                                        .map((o) => ({ value: String(o.id), label: `${o.code} · ${o.name}` }))}
                                    className="mt-1"
                                />
                                <FieldError message={move.errors.outlet_id} />
                            </label>
                            <Btn
                                className="w-full justify-center"
                                disabled={!move.data.outlet_id || move.processing}
                                onClick={() => move.put(adminUrl(`/qr-bungkus/${pack.id}`), { preserveScroll: true, onSuccess: () => move.reset() })}
                            >
                                Pindahkan
                            </Btn>
                            <Btn
                                variant="outline"
                                className="w-full justify-center border-[#d0271d] text-[#b42318]"
                                onClick={() =>
                                    confirm({
                                        title: `Hapus QR ${pack.code}?`,
                                        message: 'QR ini akan menjadi "tidak dikenal" bila sudah tercetak dan ditempel. Penghapusan tercatat di log.',
                                        confirmLabel: 'Hapus QR',
                                        danger: true,
                                        onConfirm: () => router.delete(adminUrl(`/qr-bungkus/${pack.id}`)),
                                    })
                                }
                            >
                                Hapus QR
                            </Btn>
                        </div>
                    ) : (
                        <p className="text-ink mt-2 text-[12px]">
                            QR ini sudah dipindai peserta, jadi tidak bisa dipindah atau dihapus. Riwayatnya disimpan sebagai bukti.
                        </p>
                    )}
                </section>
            </div>

            <section className="mt-4 rounded-2xl bg-white p-5">
                <h3 className="text-[14px] font-extrabold">Riwayat pemindaian ({scans.length})</h3>
                {scans.length ? (
                    <div className="mt-2 overflow-x-auto">
                        <Table head={['Waktu', 'Hasil', 'Warung klaim', 'Peserta', 'Klaim']}>
                            {scans.map((s) => (
                                <tr key={s.id}>
                                    <Td className="text-[11px]">{s.at ?? '-'}</Td>
                                    <Td>
                                        <Chip tone={s.ok ? 'green' : 'red'}>{s.result}</Chip>
                                    </Td>
                                    <Td>{s.outlet ?? '-'}</Td>
                                    <Td>
                                        {s.participant_id ? (
                                            <Link href={adminUrl(`/pengguna/peserta/${s.participant_id}`)} className="hover:underline">
                                                {s.participant}
                                            </Link>
                                        ) : (
                                            '-'
                                        )}
                                    </Td>
                                    <Td>
                                        {s.claim_id ? (
                                            <Link href={adminUrl(`/semua-klaim/${s.claim_id}`)} className="hover:underline">
                                                Lihat klaim
                                            </Link>
                                        ) : (
                                            '-'
                                        )}
                                    </Td>
                                </tr>
                            ))}
                        </Table>
                    </div>
                ) : (
                    <p className="text-ink py-6 text-center text-[12px]">Belum pernah dipindai.</p>
                )}
            </section>
            {confirmDialog}
        </AdminLayout>
    );
}
