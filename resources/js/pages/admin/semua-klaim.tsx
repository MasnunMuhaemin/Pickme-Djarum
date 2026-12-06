import {
    Btn,
    Chip,
    DateInput,
    ExportButton,
    SearchInput,
    SelectInput,
    Table,
    TableSteps,
    Td,
    Thumb,
    nextSort,
    sortText,
    useServerSearch,
} from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link, router } from '@inertiajs/react';
import { useMemo } from 'react';

type ClaimRow = {
    id: number;
    code: string;
    at: string | null;
    participant_id: number;
    participant: string;
    whatsapp: string;
    outlet_id: number;
    outlet: string;
    slot: string | null;
    pack_code: string | null;
    reward: string;
    value: number | null;
    voucher_code: string | null;
    status: string;
    flags: string[];
    partner_id: number | null;
    partner: string | null;
    redeemed_at: string | null;
    photo_url: string | null;
    proof_url: string | null;
};

type Filters = {
    q: string;
    status: string;
    dari: string | null;
    sampai: string | null;
    warung: string;
    mitra: string;
    area: string;
    hadiah: string;
    sort: string;
    dir: string;
};

const SORT_LABEL: Record<string, string> = {
    code: 'Kode klaim',
    at: 'Waktu',
    participant: 'Peserta',
    outlet: 'Warung',
    value: 'Nilai',
    redeemed_at: 'Waktu tukar',
    status: 'Status',
};

const rupiah = (v: number | null) => (v ? `Rp${v.toLocaleString('id-ID')}` : '-');

/** Tabel lengkap klaim: semua kolom, filter lintas entitas, dan tautan ke detail terkait. */
export default function SemuaKlaim({
    claims,
    filters,
    options,
    pagination,
}: {
    claims: { data: ClaimRow[] };
    filters: Filters;
    options: {
        outlets: { id: number; code: string; name: string }[];
        partners: { id: number; name: string }[];
        areas: { id: number; name: string }[];
        statuses: Record<string, string>;
        gifts: Record<string, string>;
    };
    pagination: { current: number; last: number; total: number };
}) {
    const apply = useMemo(() => {
        return (next: Partial<Filters>) =>
            router.get(adminUrl('/semua-klaim'), { ...filters, ...next }, { preserveScroll: true, preserveState: true });
    }, [filters]);
    const open = (id: number) => router.visit(adminUrl(`/semua-klaim/${id}`));
    const [q, setQ] = useServerSearch(filters.q, (value) => value !== filters.q && apply({ q: value }));

    return (
        <AdminLayout active="semua-klaim" title="Semua klaim" subtitle={`${pagination.total} klaim · semua peserta, warung, dan mitra`}>
            <div className="mt-3 flex justify-end">
                <ExportButton
                    href={adminUrl(
                        `/semua-klaim/ekspor?${new URLSearchParams(
                            Object.entries(filters).filter((e): e is [string, string] => Boolean(e[1])),
                        ).toString()}`,
                    )}
                    count={pagination.total}
                    unit="klaim"
                    active={[
                        filters.q && `cari "${filters.q}"`,
                        filters.status && `status ${options.statuses[filters.status] ?? filters.status}`,
                        filters.warung && `warung ${options.outlets.find((o) => String(o.id) === filters.warung)?.code ?? filters.warung}`,
                        filters.mitra && `mitra ${options.partners.find((p) => String(p.id) === filters.mitra)?.name ?? filters.mitra}`,
                        filters.area && `area ${options.areas.find((a) => String(a.id) === filters.area)?.name ?? filters.area}`,
                        filters.hadiah && `kotak ${options.gifts[filters.hadiah] ?? filters.hadiah}`,
                        (filters.dari || filters.sampai) && `tanggal ${filters.dari ?? '...'} s/d ${filters.sampai ?? '...'}`,
                        sortText(SORT_LABEL[filters.sort], filters.dir),
                    ]}
                />
            </div>
            <div className="mt-4 flex flex-wrap gap-2">
                <SearchInput value={q} onChange={setQ} placeholder="Cari kode klaim, nama, WA, atau kode voucher" className="min-w-[260px] flex-1" />
                <SelectInput
                    value={filters.status}
                    onChange={(v) => apply({ status: v })}
                    placeholder="Semua status"
                    className="w-44"
                    options={Object.entries(options.statuses).map(([value, label]) => ({ value, label }))}
                />
                <SelectInput
                    value={filters.warung}
                    onChange={(v) => apply({ warung: v })}
                    placeholder="Semua warung"
                    className="w-44"
                    options={options.outlets.map((o) => ({ value: String(o.id), label: `${o.code} · ${o.name}` }))}
                />
                <SelectInput
                    value={filters.mitra}
                    onChange={(v) => apply({ mitra: v })}
                    placeholder="Semua mitra"
                    className="w-44"
                    options={options.partners.map((p) => ({ value: String(p.id), label: p.name }))}
                />
                <SelectInput
                    value={filters.area}
                    onChange={(v) => apply({ area: v })}
                    placeholder="Semua area"
                    className="w-44"
                    options={options.areas.map((a) => ({ value: String(a.id), label: a.name }))}
                />
                <SelectInput
                    value={filters.hadiah}
                    onChange={(v) => apply({ hadiah: v })}
                    placeholder="Semua benefit"
                    className="w-44"
                    options={Object.entries(options.gifts).map(([value, label]) => ({ value, label }))}
                />
                <DateInput value={filters.dari ?? ''} onChange={(v) => apply({ dari: v || null })} className="w-40" />
                <DateInput value={filters.sampai ?? ''} onChange={(v) => apply({ sampai: v || null })} className="w-40" />
            </div>

            <div className="mt-4 rounded-2xl bg-white p-4">
                <TableSteps />
                <div className="overflow-x-auto">
                    <Table
                        head={[
                            'Kode klaim',
                            'Waktu',
                            'Peserta',
                            'WhatsApp',
                            'Warung',
                            'Kotak',
                            'QR produk',
                            'Benefit',
                            'Nilai',
                            'Kode voucher',
                            'Mitra penukar',
                            'Waktu tukar',
                            'Foto bukti tukar',
                            'Status',
                            'Tanda',
                            'Foto produk',
                        ]}
                        sortKeys={[
                            'code',
                            'at',
                            'participant',
                            null,
                            'outlet',
                            null,
                            null,
                            null,
                            'value',
                            null,
                            null,
                            'redeemed_at',
                            null,
                            'status',
                            null,
                            null,
                        ]}
                        sort={filters.sort ? { key: filters.sort, dir: filters.dir === 'asc' ? 'asc' : 'desc' } : { key: 'at', dir: 'desc' }}
                        onSort={(key) => {
                            const next = nextSort(
                                filters.sort ? { key: filters.sort, dir: filters.dir === 'asc' ? 'asc' : 'desc' } : { key: 'at', dir: 'desc' },
                                key,
                            );
                            apply({ sort: next.key, dir: next.dir });
                        }}
                    >
                        {claims.data.map((c) => (
                            <tr
                                key={c.id}
                                tabIndex={0}
                                aria-label={`Buka detail klaim ${c.code}`}
                                onClick={(e) => !(e.target as HTMLElement).closest('a') && open(c.id)}
                                onKeyDown={(e) => e.key === 'Enter' && open(c.id)}
                                className="hover:bg-cream/60 focus-visible:bg-lime-soft cursor-pointer outline-none"
                            >
                                <Td className="font-extrabold">
                                    <Link href={adminUrl(`/antrean-foto?q=${c.code}`)} className="hover:underline">
                                        {c.code}
                                    </Link>
                                </Td>
                                <Td className="text-[11px]">{c.at ?? '-'}</Td>
                                <Td>
                                    <Link href={adminUrl(`/pengguna/peserta/${c.participant_id}`)} className="hover:underline">
                                        {c.participant}
                                    </Link>
                                </Td>
                                <Td className="font-mono text-[11px]">{c.whatsapp}</Td>
                                <Td>
                                    <Link href={adminUrl(`/papan/${c.outlet.split(' · ')[0]}`)} className="hover:underline">
                                        {c.outlet}
                                    </Link>
                                </Td>
                                <Td>{c.slot ?? '-'}</Td>
                                <Td className="font-mono text-[11px]">{c.pack_code ?? '-'}</Td>
                                <Td>{c.reward}</Td>
                                <Td className="tabular-nums">{rupiah(c.value)}</Td>
                                <Td className="font-mono text-[11px]">{c.voucher_code ?? '-'}</Td>
                                <Td>
                                    {c.partner ? (
                                        <Link href={adminUrl(`/pembayaran?mitra=${c.partner_id}`)} className="hover:underline">
                                            {c.partner}
                                        </Link>
                                    ) : (
                                        '-'
                                    )}
                                </Td>
                                <Td className="text-[11px]">{c.redeemed_at ?? '-'}</Td>
                                <Td>
                                    {c.proof_url ? (
                                        <Thumb url={c.proof_url} label="Bukti tukar" />
                                    ) : (
                                        <span className="text-ink text-[11px]">Belum ada</span>
                                    )}
                                </Td>
                                <Td>
                                    <Chip tone={c.status === 'approved' ? 'green' : c.status === 'rejected' ? 'red' : 'yellow'}>
                                        {options.statuses[c.status] ?? c.status}
                                    </Chip>
                                </Td>
                                <Td className="text-[11px]">{c.flags.join(', ') || '-'}</Td>
                                <Td>
                                    {c.photo_url ? (
                                        <a href={c.photo_url} target="_blank" rel="noreferrer" className="hover:underline">
                                            Lihat
                                        </a>
                                    ) : (
                                        '-'
                                    )}
                                </Td>
                            </tr>
                        ))}
                    </Table>
                </div>
                {claims.data.length === 0 && <p className="text-ink py-10 text-center text-[12px]">Tidak ada klaim sesuai filter.</p>}
                <p className="text-ink mt-3 text-[11px]">
                    Halaman {pagination.current} dari {pagination.last} · {pagination.total} klaim
                </p>
                <div className="mt-2 flex gap-2">
                    {pagination.current > 1 && (
                        <Btn variant="outline" onClick={() => router.get(adminUrl('/semua-klaim'), { ...filters, page: pagination.current - 1 })}>
                            Sebelumnya
                        </Btn>
                    )}
                    {pagination.current < pagination.last && (
                        <Btn variant="outline" onClick={() => router.get(adminUrl('/semua-klaim'), { ...filters, page: pagination.current + 1 })}>
                            Berikutnya
                        </Btn>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
