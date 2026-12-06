import { type AreaOption, OutletDialog, type OutletRow } from '@/features/admin/master';
import { downloadQr } from '@/features/admin/qr';
import { Btn, ExportButton, SearchInput, SelectInput, SortButton, TableSteps, matches, sortText, useClientSort } from '@/features/admin/ui';
import AdminLayout, { PauseOutletDialog } from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { CirclePause, MapPin, Printer, QrCode, ScanLine } from 'lucide-react';
import { useState } from 'react';

type Row = OutletRow & {
    area: string | null;
    used: number;
    total: number;
    empty: boolean;
    active: boolean;
    owner: string | null;
    remaining: number;
    pack_left: number;
    archived: boolean;
    account: string;
    qr_used: boolean;
    qr_tested: string | null;
};
type Stats = { active: number; paused: number; emptySlots: number; qrUsed: number; total: number; hadiah: number };

function StatCard({ label, value, hint, icon: Icon, tone }: { label: string; value: string | number; hint: string; icon: LucideIcon; tone: string }) {
    return (
        <div className="flex items-start justify-between gap-2 rounded-2xl bg-white p-4">
            <div>
                <p className="text-ink text-[11px] font-semibold">{label}</p>
                <p className="mt-1 text-[26px] leading-none font-extrabold">{value}</p>
                <p className="text-ink mt-1 text-[10px]">{hint}</p>
            </div>
            <span className={cn('grid size-10 place-items-center rounded-full', tone)}>
                <Icon className="size-5" />
            </span>
        </div>
    );
}

/** Warung (desain admin): ringkasan, tabel semua warung dengan slot terpakai, QR, dan aksi per warung. */
export default function MasterWarung({
    stats,
    outlets,
    areas,
    voucherTypes,
    arsip,
}: {
    stats: Stats;
    outlets: Row[];
    areas: AreaOption[];
    voucherTypes: AreaOption[];
    arsip: boolean;
}) {
    const [editing, setEditing] = useState<Row | null | 'new'>(null);
    const [pausing, setPausing] = useState<Row | null>(null);
    const [q, setQ] = useState('');
    const [area, setArea] = useState('');
    const [status, setStatus] = useState('');
    const [akun, setAkun] = useState('');
    const filtered = outlets.filter(
        (o) =>
            matches(q, o.code, o.name, o.area, ...o.areas) &&
            (!area || o.area_ids.includes(Number(area))) &&
            (!status || (status === 'aktif' ? o.active : !o.active)) &&
            (!akun || (akun === 'ada' ? o.account !== 'Belum ada' : o.account === 'Belum ada')),
    );
    const [rows, sort, onSort] = useClientSort(filtered, {
        code: (o) => o.code,
        name: (o) => o.name,
        owner: (o) => o.owner,
        area: (o) => o.area ?? o.areas[0],
        used: (o) => o.used,
        remaining: (o) => o.remaining,
        qr: (o) => (o.qr_used ? 1 : 0),
        pack: (o) => o.pack_left,
        account: (o) => o.account,
        status: (o) => (o.archived ? 2 : o.active ? 0 : 1),
    });
    const th = (label: string, key: string, className = 'py-2 font-semibold') => (
        <th className={className} aria-sort={sort?.key === key ? (sort.dir === 'asc' ? 'ascending' : 'descending') : undefined}>
            <SortButton label={label} active={sort?.key === key} dir={sort?.dir} onClick={() => onSort(key)} />
        </th>
    );
    // Export membawa filter dan urutan yang sama dengan tabel.
    const exportQuery = new URLSearchParams(
        Object.entries({ q, area, status, akun, arsip: arsip ? '1' : '', sort: sort?.key ?? '', dir: sort?.dir ?? '' }).filter((e) => e[1] !== ''),
    ).toString();
    const SORT_LABEL: Record<string, string> = {
        code: 'Titik',
        name: 'Nama warung',
        owner: 'Pemilik',
        area: 'Area',
        used: 'Terpakai',
        remaining: 'Sisa',
        qr: 'QR',
        pack: 'QR produk',
        account: 'Akun',
        status: 'Status',
    };

    return (
        <AdminLayout active="md-warung" title="Warung" subtitle={`${stats.total} warung, ${stats.hadiah} kotak`}>
            <div className="-mt-2 mb-4 flex flex-wrap justify-end gap-2">
                <Link
                    href={adminUrl('/cetak-voucher')}
                    className="border-ink flex h-9 items-center gap-1.5 rounded-full border-2 bg-white px-4 text-[12px] font-extrabold"
                >
                    <Printer className="size-4" /> Cetak voucher
                </Link>
                <Btn data-manage variant="yellow" className="h-9 rounded-full" onClick={() => setEditing('new')}>
                    Tambah warung
                </Btn>
                <Link
                    href={adminUrl('/master-data/warung/qr')}
                    className="border-ink flex h-9 items-center rounded-full border-2 bg-white px-4 text-[12px] font-extrabold"
                >
                    Cetak semua QR
                </Link>
                <Link
                    href={arsip ? adminUrl('/master-data/warung') : adminUrl('/master-data/warung?arsip=1')}
                    className="border-ink flex h-9 items-center rounded-full border-2 bg-white px-4 text-[12px] font-extrabold"
                >
                    {arsip ? 'Lihat warung aktif' : 'Lihat arsip'}
                </Link>
            </div>

            <div className="grid grid-cols-2 gap-4 xl:grid-cols-4">
                <StatCard label="Warung aktif" value={stats.active} hint={`dari ${stats.total} titik`} icon={MapPin} tone="bg-lime text-ink" />
                <StatCard
                    label="Warung dijeda"
                    value={stats.paused}
                    hint="peserta diarahkan ke warung lain"
                    icon={CirclePause}
                    tone="bg-[#fde0dc] text-[#b42318]"
                />
                <StatCard
                    label="Kotak tersisa"
                    value={stats.emptySlots}
                    hint={`dari ${stats.hadiah} kotak`}
                    icon={ScanLine}
                    tone="bg-[#e9e2bf] text-ink"
                />
                <StatCard
                    label="QR sudah dipakai"
                    value={`${stats.qrUsed} / ${stats.total}`}
                    hint="sudah ada klaim pertama"
                    icon={QrCode}
                    tone="bg-[#fff1d6] text-[#b07a12]"
                />
            </div>

            <section className="mt-4 rounded-2xl bg-white p-4">
                <div className="mb-3 flex flex-wrap gap-2">
                    <SearchInput value={q} onChange={setQ} placeholder="Cari kode, nama, atau area" className="max-w-sm min-w-[220px] flex-1" />
                    <SelectInput
                        value={area}
                        onChange={setArea}
                        placeholder="Semua area"
                        options={areas.map((a) => ({ value: String(a.id), label: a.name }))}
                        className="w-44"
                    />
                    <SelectInput
                        value={status}
                        onChange={setStatus}
                        placeholder="Semua status"
                        options={[
                            { value: 'aktif', label: 'Aktif' },
                            { value: 'dijeda', label: 'Dijeda' },
                        ]}
                        className="w-44"
                    />
                    <SelectInput
                        value={akun}
                        onChange={setAkun}
                        placeholder="Akun warung: semua"
                        options={[
                            { value: 'ada', label: 'Sudah punya akun' },
                            { value: 'belum', label: 'Belum punya akun' },
                        ]}
                        className="w-48"
                    />
                </div>
                <div className="mb-3 flex flex-wrap items-start justify-between gap-3">
                    <TableSteps />
                    <ExportButton
                        className="ml-auto"
                        href={adminUrl(`/master-data/warung/ekspor${exportQuery ? `?${exportQuery}` : ''}`)}
                        count={rows.length}
                        unit="warung"
                        active={[
                            q && `cari "${q}"`,
                            area && `area ${areas.find((a) => String(a.id) === area)?.name ?? area}`,
                            status && `status ${status}`,
                            akun && (akun === 'ada' ? 'sudah punya akun' : 'belum punya akun'),
                            arsip && 'termasuk arsip',
                            sortText(sort ? SORT_LABEL[sort.key] : undefined, sort?.dir),
                        ]}
                    />
                </div>
                <p className="text-ink mb-1 text-[11px] font-bold">{rows.length} warung</p>
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[1440px] text-[12px] [&_td]:pr-4 [&_td]:whitespace-nowrap [&_th]:pr-4 [&_th]:whitespace-nowrap">
                        <thead>
                            <tr className="text-ink text-left text-[11px]">
                                {th('Titik', 'code', 'py-2 pl-3 font-semibold')}
                                {th('Nama warung', 'name')}
                                {th('Pemilik', 'owner')}
                                <th className="py-2 font-semibold">WhatsApp</th>
                                {th('Area', 'area')}
                                <th className="py-2 font-semibold">Koordinat</th>
                                <th className="py-2 font-semibold">Jenis voucher</th>
                                <th className="py-2 font-semibold">
                                    <span className="inline-flex gap-2">
                                        <SortButton label="Terpakai" active={sort?.key === 'used'} dir={sort?.dir} onClick={() => onSort('used')} />
                                        <SortButton
                                            label="Sisa"
                                            active={sort?.key === 'remaining'}
                                            dir={sort?.dir}
                                            onClick={() => onSort('remaining')}
                                        />
                                    </span>
                                </th>
                                {th('QR', 'qr')}
                                {th('QR produk', 'pack')}
                                {th('Akun', 'account')}
                                {th('Status', 'status')}
                                <th className="py-2 pr-3 font-semibold">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-ink/5 divide-y">
                            {rows.map((o) => (
                                <tr
                                    key={o.id}
                                    onClick={() => router.visit(adminUrl(`/papan/${o.code}`))}
                                    className="hover:bg-cream/50 cursor-pointer"
                                    title="Buka detail board"
                                >
                                    <td className="py-2.5 pl-3 font-extrabold">{o.code}</td>
                                    <td className="py-2.5 font-bold">{o.name}</td>
                                    <td className="py-2.5">{o.owner ?? '-'}</td>
                                    <td className="py-2.5 font-mono text-[11px]">{o.whatsapp ?? '-'}</td>
                                    <td className="text-ink py-2.5">{o.area ?? o.areas[0] ?? '-'}</td>
                                    <td className="text-ink py-2.5 text-[11px]">{o.location || '-'}</td>
                                    <td className="text-ink py-2.5 text-[11px]">{o.voucher_types.join(', ') || '-'}</td>
                                    <td className="py-2.5">
                                        <span className="font-bold tabular-nums">
                                            {o.used}/{o.total} · sisa {o.remaining}
                                        </span>
                                        <span className="bg-cream-deep mt-1 block h-2 w-24 overflow-hidden rounded-full">
                                            <span
                                                className="bg-lime block h-full rounded-full"
                                                style={{ width: `${o.total ? (o.used / o.total) * 100 : 0}%` }}
                                            />
                                        </span>
                                    </td>
                                    <td className="py-2.5">
                                        {o.qr_tested ? (
                                            <span className="bg-lime-soft rounded-full px-2.5 py-0.5 text-[10px] font-extrabold">Lolos uji scan</span>
                                        ) : (
                                            <span className="rounded-full bg-[#fff1d6] px-2.5 py-0.5 text-[10px] font-extrabold text-[#7a5410]">
                                                Belum diuji
                                            </span>
                                        )}
                                        <span className="text-ink block text-[10px]">{o.qr_used ? 'dipakai peserta' : 'belum dipakai'}</span>
                                    </td>
                                    <td className="py-2.5 text-[11px]">
                                        {o.pack_left > 0 ? (
                                            <span className="font-bold tabular-nums">sisa {o.pack_left}</span>
                                        ) : (
                                            <span className="rounded-full bg-[#fde0dc] px-2.5 py-0.5 text-[10px] font-extrabold text-[#b42318]">
                                                Habis
                                            </span>
                                        )}
                                    </td>
                                    <td className="py-2.5 text-[11px]">{o.account}</td>
                                    <td className="py-2.5">
                                        <span
                                            className={cn(
                                                'rounded-full px-2.5 py-0.5 text-[10px] font-extrabold',
                                                o.archived ? 'bg-[#e9e2bf]' : o.active ? 'bg-lime' : 'bg-[#fde0dc] text-[#b42318]',
                                            )}
                                        >
                                            {o.archived ? 'Diarsipkan' : o.active ? 'Aktif' : 'Dijeda'}
                                        </span>
                                        {o.empty && <span className="mt-1 block text-[10px] font-bold text-[#b07a12]">Belum terisi</span>}
                                    </td>
                                    <td className="py-2.5 pr-3">
                                        {/* Tombol aksi tidak ikut membuka detail baris. */}
                                        <span className="flex items-center gap-3 font-extrabold" onClick={(e) => e.stopPropagation()}>
                                            <button
                                                type="button"
                                                onClick={() => downloadQr(o.qr, o.code, [`${o.code} · ${o.name}`])}
                                                className="hover:underline"
                                            >
                                                Unduh QR
                                            </button>
                                            <button data-manage type="button" onClick={() => setEditing(o)} className="hover:underline">
                                                Ubah
                                            </button>
                                            {o.active && !o.archived && (
                                                <button
                                                    data-manage
                                                    type="button"
                                                    onClick={() => setPausing(o)}
                                                    className="text-[#b42318] hover:underline"
                                                >
                                                    Jeda
                                                </button>
                                            )}
                                            {!o.active && !o.archived && (
                                                <button
                                                    data-manage
                                                    type="button"
                                                    onClick={() =>
                                                        router.post(
                                                            adminUrl('/darurat/lanjutkan'),
                                                            { scope: 'outlet', outlet_id: o.id },
                                                            { preserveScroll: true },
                                                        )
                                                    }
                                                    className="hover:underline"
                                                >
                                                    Lanjutkan
                                                </button>
                                            )}
                                            <button
                                                data-manage
                                                type="button"
                                                onClick={() => router.put(adminUrl(`/master-data/titik/${o.id}/arsip`), {}, { preserveScroll: true })}
                                                className="hover:underline"
                                            >
                                                {o.archived ? 'Kembalikan' : 'Arsipkan'}
                                            </button>
                                        </span>
                                    </td>
                                </tr>
                            ))}
                            {rows.length === 0 && (
                                <tr>
                                    <td colSpan={7} className="text-ink py-8 text-center">
                                        {q ? `Tidak ada warung yang cocok dengan "${q}".` : 'Belum ada warung.'}
                                    </td>
                                </tr>
                            )}
                        </tbody>
                    </table>
                </div>
                <p className="text-ink mt-3 text-[11px]">
                    Warung yang dijeda tetap tercatat; peserta yang scan QR-nya melihat halaman istirahat. Area kos dan jenis voucher diatur lewat
                    Ubah.
                </p>
            </section>

            {editing && (
                <OutletDialog
                    outlet={editing === 'new' ? null : editing}
                    areas={areas}
                    voucherTypes={voucherTypes}
                    onClose={() => setEditing(null)}
                />
            )}
            {pausing && <PauseOutletDialog outlet={pausing} used={pausing.used} total={pausing.total} onClose={() => setPausing(null)} />}
        </AdminLayout>
    );
}
