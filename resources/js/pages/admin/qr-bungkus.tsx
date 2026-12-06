import { downloadQrZip } from '@/features/admin/qr';
import {
    Btn,
    Card,
    Chip,
    ExportButton,
    FieldError,
    Modal,
    SearchInput,
    SelectInput,
    Table,
    TableSteps,
    Td,
    TextInput,
    nextSort,
    sortText,
    useConfirm,
    useServerSearch,
} from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link, router, useForm } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { useMemo, useState } from 'react';

type OutletRow = { id: number; code: string; name: string; total: number; used: number; reserved: number; qr_required: boolean };
type CodeRow = {
    id: number;
    code: string;
    outlet: string | null;
    batch: string;
    status: string;
    participant_id: number | null;
    participant: string | null;
    claim_id: number | null;
    claim: string | null;
    used_at: string | null;
};
type Attempt = {
    id: number;
    at: string | null;
    result: string;
    code: string | null;
    outlet: string | null;
    participant_id: number | null;
    participant: string | null;
};
type Filters = { q: string; warung: string; status: string; sort: string; dir: string };

const SORT_LABEL: Record<string, string> = { code: 'Kode QR', outlet: 'Warung', status: 'Status', used_at: 'Dipakai' };

function Stat({ label, value, hint }: { label: string; value: string | number; hint: string }) {
    return (
        <div className="rounded-2xl bg-white p-4">
            <p className="text-ink text-[11px] font-semibold">{label}</p>
            <p className="mt-1 text-[24px] leading-none font-extrabold tabular-nums">{value}</p>
            <p className="text-ink mt-1 text-[10px]">{hint}</p>
        </div>
    );
}

/** QR produk rokok: kode per warung, sekali pakai. Buat, cetak, pantau pemakaian, dan percobaan gagal. */
export default function QrBungkus({
    summary,
    outlets,
    codes,
    pagination,
    attempts,
    sharedCodes,
    filters,
}: {
    summary: { total: number; used: number; reserved: number; failed: number; shared: number };
    outlets: OutletRow[];
    codes: { data: CodeRow[] };
    pagination: { current: number; last: number; total: number };
    attempts: Attempt[];
    sharedCodes: Record<string, number>;
    filters: Filters;
}) {
    const apply = useMemo(
        () => (next: Partial<Filters> & { page?: number }) =>
            router.get(
                adminUrl('/qr-bungkus'),
                Object.fromEntries(Object.entries({ ...filters, ...next }).filter((e) => e[1] !== '' && e[1] !== undefined)),
                { preserveScroll: true, preserveState: true },
            ),
        [filters],
    );
    const [q, setQ] = useServerSearch(filters.q, (value) => value !== filters.q && apply({ q: value }));
    const sort = filters.sort ? { key: filters.sort, dir: filters.dir === 'asc' ? ('asc' as const) : ('desc' as const) } : null;
    const make = useForm({ outlet_id: '', count: '60' });
    // Ubah per warung: jumlah QR yang benar, pindah sisa ke warung lain, atau hapus sisa.
    const [editing, setEditing] = useState<OutletRow | null>(null);
    const total = useForm({ total: '' });
    const relocate = useForm({ outlet_id: '' });
    function openEdit(o: OutletRow) {
        total.setData('total', String(o.total));
        relocate.setData('outlet_id', '');
        total.clearErrors();
        relocate.clearErrors();
        setEditing(o);
    }
    const [confirm, confirmDialog] = useConfirm();
    // Unduh langsung (satu file ZIP berisi PNG per QR), tanpa tab baru atau dialog cetak. null = semua warung.
    const [downloading, setDownloading] = useState<number | 'all' | null>(null);
    async function downloadQrs(o: OutletRow | null) {
        setDownloading(o ? o.id : 'all');
        try {
            const response = await fetch(adminUrl(`/qr-bungkus/unduh${o ? `?warung=${o.id}` : ''}`), { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error(String(response.status));
            const { outlets: groups } = (await response.json()) as {
                outlets: { code: string; name: string; codes: { no: number; code: string }[] }[];
            };
            const items = groups.flatMap((g) =>
                g.codes.map(({ no, code }) => ({
                    value: code,
                    // Semua warung: satu folder per warung di dalam file.
                    file: `${o ? '' : `${g.code}/`}No-${String(no).padStart(3, '0')}-${code}`,
                    caption: [`No. ${no} · ${g.code} · ${g.name}`, code],
                })),
            );
            if (!items.length) {
                window.alert('Tidak ada QR yang belum dipakai untuk diunduh.');
                return;
            }
            await downloadQrZip(items, o ? `QR-produk-${o.code}.zip` : 'QR-produk-semua-warung.zip');
        } catch {
            window.alert('QR belum bisa diunduh. Periksa koneksi, lalu coba lagi.');
        } finally {
            setDownloading(null);
        }
    }
    const open = (id: number) => router.visit(adminUrl(`/qr-bungkus/${id}`));
    const exportQuery = new URLSearchParams(Object.entries(filters).filter((e): e is [string, string] => Boolean(e[1]))).toString();

    return (
        <AdminLayout active="qr-bungkus" title="QR produk" subtitle="QR di produk: berlaku di satu warung dan sekali pakai">
            <div className="mt-2 grid grid-cols-2 gap-4 xl:grid-cols-4">
                <Stat label="QR dibuat" value={summary.total.toLocaleString('id-ID')} hint="semua warung" />
                <Stat
                    label="Sudah dipakai klaim"
                    value={summary.used.toLocaleString('id-ID')}
                    hint={`${summary.reserved.toLocaleString('id-ID')} sudah dipindai · sisa ${(summary.total - summary.used - summary.reserved).toLocaleString('id-ID')}`}
                />
                <Stat label="Percobaan gagal" value={summary.failed.toLocaleString('id-ID')} hint="tidak terbaca, warung lain, sudah dipakai" />
                <Stat label="QR dicoba banyak akun" value={summary.shared} hint="perlu diperiksa" />
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_320px]">
                <Card
                    title="Per warung"
                    right={
                        <Btn data-manage variant="outline" disabled={downloading !== null} onClick={() => downloadQrs(null)}>
                            <Download className="size-3.5" />
                            {downloading === 'all' ? 'Menyiapkan…' : 'Unduh QR semua warung'}
                        </Btn>
                    }
                >
                    <p className="text-ink mb-2 text-[11px]">
                        Unduh QR berisi QR yang belum dipakai, siap dicetak dan ditempel di produk. Setiap gambar diberi nomor, nama warung, dan kode
                        di bawah QR. Semua warung: satu file berisi folder per warung.
                    </p>
                    <Table head={['Warung', 'Nama', 'Dibuat', 'Dipakai', 'Dipindai', 'Sisa', '']}>
                        {outlets.map((o) => (
                            <tr key={o.id}>
                                <Td className="font-extrabold">{o.code}</Td>
                                <Td>
                                    {o.name}
                                    {!o.qr_required && (
                                        <Chip tone="yellow" className="ml-2">
                                            Tanpa scan QR
                                        </Chip>
                                    )}
                                </Td>
                                <Td className="tabular-nums">{o.total}</Td>
                                <Td className="tabular-nums">{o.used}</Td>
                                <Td className="tabular-nums">{o.reserved}</Td>
                                <Td className="tabular-nums">
                                    {o.total - o.used - o.reserved === 0 && o.total > 0 ? (
                                        <Chip tone="red">Habis</Chip>
                                    ) : (
                                        o.total - o.used - o.reserved
                                    )}
                                </Td>
                                <Td className="text-right">
                                    <span className="flex justify-end gap-3 text-[11px] font-extrabold">
                                        <button data-manage type="button" onClick={() => openEdit(o)} className="hover:underline">
                                            Ubah
                                        </button>
                                        <button
                                            data-manage
                                            type="button"
                                            onClick={() =>
                                                confirm({
                                                    title: o.qr_required ? `Klaim di ${o.code} tanpa scan QR?` : `Wajibkan scan QR di ${o.code}?`,
                                                    message: o.qr_required
                                                        ? 'Peserta cukup foto produk untuk klaim di warung ini, tanpa scan QR produk. Batas klaim harian tetap berlaku. Data QR tidak berubah.'
                                                        : 'Peserta kembali wajib scan QR produk warung ini saat klaim.',
                                                    confirmLabel: o.qr_required ? 'Matikan wajib QR' : 'Wajibkan QR',
                                                    danger: o.qr_required,
                                                    onConfirm: () =>
                                                        router.post(adminUrl(`/qr-bungkus/warung/${o.id}/wajib`), {}, { preserveScroll: true }),
                                                })
                                            }
                                            className="hover:underline"
                                        >
                                            {o.qr_required ? 'Matikan wajib QR' : 'Wajibkan QR'}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => apply({ warung: String(o.id), page: undefined })}
                                            className="hover:underline"
                                        >
                                            Lihat kode
                                        </button>
                                        {o.total - o.used - o.reserved > 0 && (
                                            <button
                                                data-manage
                                                type="button"
                                                disabled={downloading !== null}
                                                onClick={() => downloadQrs(o)}
                                                className="hover:underline disabled:opacity-60"
                                            >
                                                {downloading === o.id ? 'Menyiapkan…' : 'Unduh QR'}
                                            </button>
                                        )}
                                    </span>
                                </Td>
                            </tr>
                        ))}
                    </Table>
                </Card>

                <Card title="Buat QR baru">
                    <div data-manage className="space-y-3">
                        <label className="block text-[11px] font-bold">
                            Warung
                            <SelectInput
                                value={make.data.outlet_id}
                                onChange={(v) => make.setData('outlet_id', v)}
                                placeholder="Pilih warung"
                                options={outlets.map((o) => ({ value: String(o.id), label: `${o.code} · ${o.name}` }))}
                                className="mt-1"
                            />
                            <FieldError message={make.errors.outlet_id} />
                        </label>
                        <label className="block text-[11px] font-bold">
                            Jumlah QR
                            <TextInput
                                type="number"
                                min={1}
                                max={2000}
                                value={make.data.count}
                                onChange={(e) => make.setData('count', e.target.value)}
                                className="mt-1"
                            />
                            <FieldError message={make.errors.count} />
                        </label>
                        <Btn
                            className="w-full justify-center"
                            disabled={!make.data.outlet_id || !Number(make.data.count) || make.processing}
                            onClick={() => make.post(adminUrl('/qr-bungkus'), { preserveScroll: true, onSuccess: () => make.reset('count') })}
                        >
                            Buat QR
                        </Btn>
                        <p className="text-ink text-[11px]">Kode acak dan unik. QR hanya berlaku di warung yang dipilih dan sekali pakai.</p>
                    </div>
                </Card>
            </div>

            <Card title={`${pagination.total.toLocaleString('id-ID')} kode`} className="mt-4">
                <div className="mb-3 flex flex-wrap gap-2">
                    <SearchInput
                        value={q}
                        onChange={setQ}
                        placeholder="Cari kode QR, nama peserta, atau kode klaim"
                        className="min-w-[240px] flex-1"
                    />
                    <SelectInput
                        value={filters.warung}
                        onChange={(v) => apply({ warung: v, page: undefined })}
                        placeholder="Semua warung"
                        options={outlets.map((o) => ({ value: String(o.id), label: o.code }))}
                        className="w-40"
                    />
                    <SelectInput
                        value={filters.status}
                        onChange={(v) => apply({ status: v, page: undefined })}
                        placeholder="Semua status"
                        options={[
                            { value: 'unused', label: 'Belum dipakai' },
                            { value: 'reserved', label: 'Sudah dipindai' },
                            { value: 'used', label: 'Sudah dipakai' },
                        ]}
                        className="w-40"
                    />
                </div>
                <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                    <TableSteps />
                    <ExportButton
                        className="ml-auto"
                        href={adminUrl(`/qr-bungkus/ekspor${exportQuery ? `?${exportQuery}` : ''}`)}
                        count={pagination.total}
                        unit="kode"
                        active={[
                            filters.q && `cari "${filters.q}"`,
                            filters.warung && `warung ${outlets.find((o) => String(o.id) === filters.warung)?.code ?? filters.warung}`,
                            filters.status && ({ used: 'sudah dipakai', reserved: 'sudah dipindai' }[filters.status] ?? 'belum dipakai'),
                            sortText(sort ? SORT_LABEL[sort.key] : undefined, sort?.dir),
                        ]}
                    />
                </div>
                <Table
                    head={['Kode QR', 'Warung', 'Batch', 'Status', 'Peserta', 'Klaim', 'Dipakai', 'Dicoba akun lain']}
                    sortKeys={['code', 'outlet', null, 'status', null, null, 'used_at', null]}
                    sort={sort ?? { key: 'used_at', dir: 'desc' }}
                    onSort={(key) => {
                        const next = nextSort(sort ?? { key: 'used_at', dir: 'desc' }, key);
                        apply({ sort: next.key, dir: next.dir, page: undefined });
                    }}
                >
                    {codes.data.map((c) => (
                        <tr
                            key={c.id}
                            tabIndex={0}
                            aria-label={`Buka detail QR ${c.code}`}
                            onClick={(e) => !(e.target as HTMLElement).closest('a') && open(c.id)}
                            onKeyDown={(e) => e.key === 'Enter' && open(c.id)}
                            className="hover:bg-cream/60 focus-visible:bg-lime-soft cursor-pointer outline-none"
                        >
                            <Td className="font-mono text-[11px] font-bold">{c.code}</Td>
                            <Td>{c.outlet ?? '-'}</Td>
                            <Td className="text-ink text-[11px]">{c.batch}</Td>
                            <Td>
                                {c.status === 'used' ? (
                                    <Chip tone="green">Sudah dipakai</Chip>
                                ) : c.status === 'reserved' ? (
                                    <Chip tone="yellow">Sudah dipindai</Chip>
                                ) : (
                                    <Chip>Belum dipakai</Chip>
                                )}
                            </Td>
                            <Td>
                                {c.participant_id ? (
                                    <Link href={adminUrl(`/pengguna/peserta/${c.participant_id}`)} className="hover:underline">
                                        {c.participant}
                                    </Link>
                                ) : (
                                    '-'
                                )}
                            </Td>
                            <Td className="font-mono text-[11px]">
                                {c.claim_id ? (
                                    <Link href={adminUrl(`/semua-klaim/${c.claim_id}`)} className="hover:underline">
                                        {c.claim}
                                    </Link>
                                ) : (
                                    '-'
                                )}
                            </Td>
                            <Td className="text-[11px]">{c.used_at ?? '-'}</Td>
                            <Td>{sharedCodes[c.code] ? <Chip tone="red">{sharedCodes[c.code]} akun</Chip> : '-'}</Td>
                        </tr>
                    ))}
                </Table>
                {codes.data.length === 0 && <p className="text-ink py-8 text-center text-[12px]">Belum ada kode sesuai filter.</p>}
                <div className="mt-3 flex items-center gap-2 text-[12px]">
                    {pagination.current > 1 && (
                        <Btn variant="outline" onClick={() => apply({ page: pagination.current - 1 })}>
                            Sebelumnya
                        </Btn>
                    )}
                    <span className="text-ink">
                        Halaman {pagination.current} dari {pagination.last}
                    </span>
                    {pagination.current < pagination.last && (
                        <Btn variant="outline" onClick={() => apply({ page: pagination.current + 1 })}>
                            Berikutnya
                        </Btn>
                    )}
                </div>
            </Card>

            <Card title="Percobaan gagal terbaru" className="mt-4">
                <p className="text-ink mb-2 text-[11px]">
                    100 percobaan terakhir yang ditolak: QR tidak terbaca, QR warung, kode tidak dikenal, QR dari warung lain, atau QR yang sudah
                    dipakai.
                </p>
                {attempts.length ? (
                    <Table head={['Waktu', 'Hasil', 'Kode', 'Warung klaim', 'Peserta']}>
                        {attempts.map((a) => (
                            <tr key={a.id}>
                                <Td className="text-[11px]">{a.at ?? '-'}</Td>
                                <Td>
                                    <Chip tone={a.result === 'Sudah dipakai' || a.result === 'Warung lain' ? 'red' : 'yellow'}>{a.result}</Chip>
                                </Td>
                                <Td className="font-mono text-[11px]">{a.code ?? '-'}</Td>
                                <Td>{a.outlet ?? '-'}</Td>
                                <Td>
                                    {a.participant_id ? (
                                        <Link href={adminUrl(`/pengguna/peserta/${a.participant_id}`)} className="hover:underline">
                                            {a.participant}
                                        </Link>
                                    ) : (
                                        '-'
                                    )}
                                </Td>
                            </tr>
                        ))}
                    </Table>
                ) : (
                    <p className="text-ink py-6 text-center text-[12px]">Belum ada percobaan gagal.</p>
                )}
            </Card>
            <Modal open={Boolean(editing)} onClose={() => setEditing(null)}>
                {editing && (
                    <>
                        <h3 className="pr-8 text-[15px] font-extrabold">
                            Ubah QR produk {editing.code} · {editing.name}
                        </h3>
                        <p className="text-ink mt-1 text-[12px]">
                            Sekarang {editing.total} QR: {editing.used} dipakai, {editing.reserved} sudah dipindai,{' '}
                            {editing.total - editing.used - editing.reserved} sisa. QR yang sudah dipindai atau dipakai tidak bisa dihapus atau
                            dipindah.
                        </p>

                        <label className="mt-4 block text-[11px] font-bold">
                            Jumlah QR seharusnya
                            <TextInput
                                type="number"
                                min={editing.used + editing.reserved}
                                max={5000}
                                value={total.data.total}
                                onChange={(e) => total.setData('total', e.target.value)}
                                className="mt-1"
                            />
                            <span className="text-ink mt-1 block text-[11px] font-normal">
                                Lebih besar: QR baru dibuat. Lebih kecil: QR yang belum dipindai dihapus, mulai dari yang terbaru. Minimal{' '}
                                {editing.used + editing.reserved}.
                            </span>
                            <FieldError message={total.errors.total} />
                        </label>
                        <Btn
                            className="mt-2 w-full justify-center"
                            disabled={total.data.total === '' || Number(total.data.total) === editing.total || total.processing}
                            onClick={() =>
                                total.put(adminUrl(`/qr-bungkus/warung/${editing.id}`), { preserveScroll: true, onSuccess: () => setEditing(null) })
                            }
                        >
                            Simpan jumlah
                        </Btn>

                        <div className="border-ink/10 mt-4 border-t pt-4">
                            <label className="block text-[11px] font-bold">
                                Salah warung? Pindahkan semua sisa ke
                                <SelectInput
                                    value={relocate.data.outlet_id}
                                    onChange={(v) => relocate.setData('outlet_id', v)}
                                    placeholder="Pilih warung"
                                    options={outlets
                                        .filter((o) => o.id !== editing.id)
                                        .map((o) => ({ value: String(o.id), label: `${o.code} · ${o.name}` }))}
                                    className="mt-1"
                                />
                                <FieldError message={relocate.errors.outlet_id} />
                            </label>
                            <Btn
                                variant="outline"
                                className="mt-2 w-full justify-center"
                                disabled={!relocate.data.outlet_id || editing.total - editing.used - editing.reserved === 0 || relocate.processing}
                                onClick={() =>
                                    relocate.put(adminUrl(`/qr-bungkus/warung/${editing.id}/pindah`), {
                                        preserveScroll: true,
                                        onSuccess: () => setEditing(null),
                                    })
                                }
                            >
                                Pindahkan {editing.total - editing.used - editing.reserved} QR sisa
                            </Btn>
                        </div>

                        <div className="border-ink/10 mt-4 border-t pt-4">
                            <Btn
                                variant="outline"
                                className="w-full justify-center border-[#d0271d] text-[#b42318]"
                                disabled={editing.total - editing.used - editing.reserved === 0}
                                onClick={() => {
                                    const target = editing;
                                    setEditing(null);
                                    confirm({
                                        title: `Hapus ${target.total - target.used - target.reserved} QR sisa ${target.code}?`,
                                        message:
                                            'Hanya QR yang belum dipindai yang dihapus. QR ini akan menjadi "tidak dikenal" bila sudah tercetak dan ditempel.',
                                        confirmLabel: 'Hapus QR',
                                        danger: true,
                                        onConfirm: () => router.delete(adminUrl(`/qr-bungkus/warung/${target.id}`), { preserveScroll: true }),
                                    });
                                }}
                            >
                                Hapus semua QR sisa
                            </Btn>
                        </div>
                    </>
                )}
            </Modal>
            {confirmDialog}
        </AdminLayout>
    );
}
