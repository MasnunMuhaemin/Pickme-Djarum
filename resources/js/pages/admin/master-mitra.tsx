import { PARTNER_TYPE_LABEL, PartnerDialog, type PartnerKind } from '@/features/admin/master';
import {
    Btn,
    BtnLink,
    Chip,
    Empty,
    ExportButton,
    Phone,
    SearchInput,
    SelectInput,
    SortButton,
    TableSteps,
    matches,
    sortText,
    useClientSort,
    useConfirm,
} from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { ChevronRight, MessageCircle, Pencil } from 'lucide-react';
import { useState } from 'react';

type PartnerRow = {
    id: number;
    name: string;
    kind: PartnerKind;
    outlet: string | null;
    whatsapp: string | null;
    wa: string | null;
    active: boolean;
    archived: boolean;
    has_pin: boolean;
    types: number;
    type_names: string;
    redeemed: number;
    redeemed_value: number;
    payout: string;
    address: string | null;
    maps_url: string | null;
    location: string;
    last_login: string | null;
    last_login_ts: number | null;
};

type Tab = 'mitra' | 'warung';

const MITRA_SORT: Record<string, string> = {
    name: 'Nama',
    login: 'Terakhir masuk',
    redeemed: 'Tukar',
    value: 'Nominal',
    payout: 'Bayar',
    status: 'Status',
};

function initialTab(): Tab {
    const q = new URLSearchParams(typeof window === 'undefined' ? '' : window.location.search).get('jenis');
    return q === 'warung' || q === 'outlet' ? 'warung' : 'mitra';
}

/**
 * Master data > Mitra & akun (PRD bagian 8). Tab Mitra berisi mitra voucher dan mitra kuota (dibedakan kolom Jenis);
 * tab Akun warung berisi akun PIN tiap warung titik.
 */
export default function MasterMitra({
    partners,
    freeOutlets,
    arsip,
}: {
    partners: PartnerRow[];
    freeOutlets: { id: number; name: string }[];
    arsip: boolean;
}) {
    const [tab, setTab] = useState<Tab>(initialTab);
    const [editing, setEditing] = useState<PartnerRow | null | 'new'>(null);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [q, setQ] = useState('');
    const [confirm, confirmDialog] = useConfirm();
    const isOutlet = tab === 'warung';
    const inTab = partners.filter((p) => (isOutlet ? p.kind === 'outlet' : p.kind !== 'outlet'));
    const [kind, setKind] = useState('');
    const [status, setStatus] = useState('');
    const filtered = inTab.filter(
        (p) =>
            matches(q, p.name, p.whatsapp, p.outlet, PARTNER_TYPE_LABEL[p.kind]) &&
            (isOutlet || !kind || p.kind === kind) &&
            (!status || (status === 'aktif' ? p.active : !p.active)),
    );
    const [rows, sort, onSort] = useClientSort(filtered, {
        name: (p) => (isOutlet ? (p.outlet ?? p.name) : p.name),
        login: (p) => p.last_login_ts,
        redeemed: (p) => p.redeemed,
        value: (p) => p.redeemed_value,
        payout: (p) => p.payout,
        status: (p) => (p.archived ? 2 : p.active ? 0 : 1),
    });
    const head = (label: string, key: string) => <SortButton label={label} active={sort?.key === key} dir={sort?.dir} onClick={() => onSort(key)} />;
    // Export membawa tab, filter, dan kata pencarian yang sama dengan tabel.
    const exportQuery = new URLSearchParams(
        Object.entries({
            jenis: isOutlet ? 'warung' : 'mitra',
            tipe: isOutlet ? '' : kind,
            status,
            q,
            arsip: arsip ? '1' : '',
            sort: sort?.key ?? '',
            dir: sort?.dir ?? '',
        }).filter((e) => e[1] !== ''),
    ).toString();
    const selected = rows.find((p) => p.id === selectedId) ?? rows[0] ?? null;

    function switchTab(next: Tab) {
        setTab(next);
        setQ('');
        setKind('');
        // Tab tersimpan di URL supaya setelah simpan admin tetap di tab yang sama.
        window.history.replaceState(window.history.state, '', `${window.location.pathname}?jenis=${next}`);
    }

    function actions(p: PartnerRow) {
        return (
            <>
                <Btn
                    data-manage
                    variant="outline"
                    className="w-full justify-center rounded-full border-2"
                    onClick={() =>
                        confirm({
                            title: `${p.has_pin ? 'Reset' : 'Buat'} PIN ${p.name}?`,
                            message: p.has_pin
                                ? 'PIN lama langsung tidak berlaku. Berikan PIN baru ke pemilik akun.'
                                : 'PIN baru akan ditampilkan sekali.',
                            confirmLabel: p.has_pin ? 'Reset PIN' : 'Buat PIN',
                            danger: p.has_pin,
                            onConfirm: () => router.post(adminUrl(`/mitra/${p.id}/pin`), {}, { preserveScroll: true }),
                        })
                    }
                >
                    {p.has_pin ? 'Reset PIN' : 'Buat PIN'}
                </Btn>
                <Btn
                    data-manage
                    variant="outline"
                    className={cn('w-full justify-center rounded-full border-2', p.active && 'border-[#d0271d] text-[#b42318]')}
                    onClick={() =>
                        confirm({
                            title: `${p.active ? 'Nonaktifkan' : 'Aktifkan'} ${p.name}?`,
                            message: p.active ? 'Akun ini tidak bisa masuk dan menukar voucher sampai diaktifkan lagi.' : undefined,
                            confirmLabel: p.active ? 'Nonaktifkan' : 'Aktifkan',
                            danger: p.active,
                            onConfirm: () => router.post(adminUrl(`/mitra/${p.id}/status`), {}, { preserveScroll: true }),
                        })
                    }
                >
                    {p.active ? 'Nonaktifkan akun' : 'Aktifkan akun'}
                </Btn>
            </>
        );
    }

    const whatsapp = (p: PartnerRow) => (p.whatsapp ? <Phone value={p.whatsapp} /> : <span className="font-bold text-[#b42318]">Belum diisi</span>);

    return (
        <AdminLayout active="md-mitra" title="Mitra dan pembayaran" subtitle="Akun, PIN, nama toko, dan tautan Google Maps mitra voucher.">
            <div className="flex flex-wrap gap-2">
                {(
                    [
                        ['mitra', 'Mitra', partners.filter((p) => p.kind !== 'outlet').length],
                        ['warung', 'Akun warung', partners.filter((p) => p.kind === 'outlet').length],
                    ] as const
                ).map(([key, label, count]) => (
                    <button
                        key={key}
                        type="button"
                        onClick={() => switchTab(key)}
                        className={cn(
                            'flex h-8 items-center gap-1.5 rounded-full px-3.5 text-[12px] font-bold transition',
                            key === tab ? 'bg-ink text-white' : 'border-ink/10 hover:bg-ink/5 border bg-white',
                        )}
                    >
                        {label}
                        <span className={cn('rounded-full px-1.5 text-[10px]', key === tab ? 'bg-lime text-ink' : 'bg-ink/5')}>{count}</span>
                    </button>
                ))}
            </div>

            <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                <p className="text-[13px] font-extrabold">
                    {inTab.length} {isOutlet ? 'akun warung' : 'mitra'} · {inTab.filter((p) => p.active).length} aktif
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <SearchInput
                        value={q}
                        onChange={setQ}
                        placeholder={isOutlet ? 'Cari warung atau nama' : 'Cari nama mitra atau nomor'}
                        className="min-w-[140px] flex-1"
                    />
                    {!isOutlet && (
                        <SelectInput
                            value={kind}
                            onChange={setKind}
                            placeholder="Semua jenis"
                            options={[
                                { value: 'umum', label: PARTNER_TYPE_LABEL.umum },
                                { value: 'kuota', label: PARTNER_TYPE_LABEL.kuota },
                            ]}
                            className="w-44"
                        />
                    )}
                    <SelectInput
                        value={status}
                        onChange={setStatus}
                        placeholder="Semua status"
                        options={[
                            { value: 'aktif', label: 'Aktif' },
                            { value: 'nonaktif', label: 'Nonaktif' },
                        ]}
                        className="w-40"
                    />
                    <a
                        href={arsip ? adminUrl('/master-data/mitra') : adminUrl('/master-data/mitra?arsip=1')}
                        className="border-ink rounded-full border-2 bg-white px-4 py-2 text-[12px] font-extrabold"
                    >
                        {arsip ? 'Lihat mitra aktif' : 'Lihat arsip'}
                    </a>
                    <Btn data-manage variant="yellow" className="rounded-full" onClick={() => setEditing('new')}>
                        {isOutlet ? 'Tambah akun warung' : 'Tambah mitra'}
                    </Btn>
                </div>
            </div>

            <div className="mt-3 flex flex-wrap items-start justify-between gap-3">
                <TableSteps />
                <ExportButton
                    className="ml-auto"
                    href={adminUrl(`/master-data/mitra/ekspor?${exportQuery}`)}
                    count={rows.length}
                    unit={isOutlet ? 'akun warung' : 'mitra'}
                    active={[
                        isOutlet ? 'tab Akun warung' : 'tab Mitra',
                        q && `cari "${q}"`,
                        kind && !isOutlet && PARTNER_TYPE_LABEL[kind as PartnerKind],
                        status && `status ${status}`,
                        arsip && 'termasuk arsip',
                        sortText(sort ? MITRA_SORT[sort.key] : undefined, sort?.dir),
                    ]}
                />
            </div>

            <div className="mt-3 grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_340px]">
                <section className="rounded-2xl bg-white p-3">
                    <div className="text-ink hidden gap-3 px-3 py-2 text-[11px] font-semibold lg:grid lg:grid-cols-[minmax(0,1.5fr)_40px_100px_104px_56px_84px_76px_76px_16px]">
                        <span>{head(isOutlet ? 'Warung' : 'Mitra', 'name')}</span>
                        <span>PIN</span>
                        <span>{head('Terakhir masuk', 'login')}</span>
                        <span>{isOutlet ? 'WhatsApp' : 'Peta Google Maps'}</span>
                        <span>{head('Tukar', 'redeemed')}</span>
                        <span>{head('Nominal', 'value')}</span>
                        <span>{head('Bayar', 'payout')}</span>
                        <span>{head('Status', 'status')}</span>
                        <span />
                    </div>
                    {rows.length === 0 && (
                        <Empty>{q ? `Tidak ada yang cocok dengan "${q}".` : isOutlet ? 'Belum ada akun warung.' : 'Belum ada mitra.'}</Empty>
                    )}
                    {rows.map((p) => (
                        <button
                            key={p.id}
                            type="button"
                            onClick={() => setSelectedId(p.id)}
                            className={cn(
                                'grid w-full grid-cols-2 gap-x-3 gap-y-1 rounded-xl px-3 py-3 text-left text-[12px] lg:grid-cols-[minmax(0,1.5fr)_40px_100px_104px_56px_84px_76px_76px_16px] lg:items-center lg:gap-3',
                                selected?.id === p.id ? 'bg-lime' : 'hover:bg-cream/60',
                            )}
                        >
                            <span className="min-w-0">
                                <span className="block truncate text-[13px] font-extrabold">{isOutlet ? (p.outlet ?? p.name) : p.name}</span>
                                <span className="text-ink block truncate text-[10px]">{isOutlet ? p.name : PARTNER_TYPE_LABEL[p.kind]}</span>
                            </span>
                            <span className="font-extrabold tracking-widest">{p.has_pin ? '••••' : '-'}</span>
                            <span className="text-ink">{p.last_login ?? 'Belum pernah'}</span>
                            <span>
                                {isOutlet ? whatsapp(p) : p.maps_url ? <Chip tone="green">Terisi</Chip> : <Chip tone="yellow">Belum diisi</Chip>}
                            </span>
                            <span>{p.redeemed}</span>
                            <span className="text-[11px]">Rp{p.redeemed_value.toLocaleString('id-ID')}</span>
                            <span className="text-[10px]">{p.payout === 'dibayar' ? 'Dibayar' : 'Menunggu'}</span>
                            <span>{p.archived ? <Chip>Diarsipkan</Chip> : p.active ? <Chip tone="green">Aktif</Chip> : <Chip>Nonaktif</Chip>}</span>
                            <ChevronRight className="hidden size-4 lg:block" />
                        </button>
                    ))}
                </section>

                {selected && (
                    <section className="rounded-2xl bg-white p-5">
                        <h2 className="text-[16px] font-extrabold">{isOutlet ? (selected.outlet ?? selected.name) : selected.name}</h2>
                        <p className="text-ink text-[11px]">
                            {PARTNER_TYPE_LABEL[selected.kind]}
                            {selected.type_names ? ` · voucher ${selected.type_names.toLowerCase()}` : ''}
                        </p>
                        <dl className="divide-ink/5 mt-3 divide-y text-[12px]">
                            {(
                                [
                                    [isOutlet ? 'Pemilik/penjaga' : 'Nama toko', selected.name],
                                    ...(isOutlet ? [] : [['Alamat', selected.address ?? '-'] as const]),
                                    ['WhatsApp', selected.whatsapp ? <Phone key="wa" value={selected.whatsapp} /> : '-'],
                                    ['Status', selected.active ? 'Aktif' : 'Nonaktif'],
                                    ['PIN', selected.has_pin ? '••••' : 'Belum dibuat'],
                                    ['Terakhir masuk', selected.last_login ?? 'Belum pernah'],
                                    ['Voucher ditukar', selected.redeemed],
                                    ['Nominal penukaran', `Rp${selected.redeemed_value.toLocaleString('id-ID')}`],
                                    ['Status bayar', selected.payout === 'dibayar' ? 'Dibayar' : 'Menunggu bayar'],
                                ] as const
                            ).map(([label, value]) => (
                                <div key={label} className="flex justify-between gap-3 py-2">
                                    <dt className="text-ink">{label}</dt>
                                    <dd className="text-right font-extrabold">{value}</dd>
                                </div>
                            ))}
                            {!isOutlet && (
                                <div className="flex items-center justify-between gap-3 py-2">
                                    <dt className="text-ink">Tautan Google Maps</dt>
                                    <dd>{selected.maps_url ? <Chip tone="green">Terisi</Chip> : <Chip tone="yellow">Belum diisi</Chip>}</dd>
                                </div>
                            )}
                        </dl>
                        <BtnLink
                            href={adminUrl(`/pembayaran?mitra=${selected.id}`)}
                            variant="outline"
                            className="mt-3 w-full justify-center rounded-full border-2"
                        >
                            Riwayat penukaran dan pembayaran
                        </BtnLink>
                        {!isOutlet && selected.maps_url && (
                            <>
                                <p className="bg-cream/70 border-ink/10 mt-2 truncate rounded-full border px-4 py-2 text-[11px]">
                                    {selected.maps_url.replace(/^https:\/\//, '')}
                                </p>
                                <BtnLink
                                    href={selected.maps_url}
                                    external
                                    variant="outline"
                                    className="mt-2 w-full justify-center rounded-full border-2"
                                >
                                    Buka di Google Maps
                                </BtnLink>
                            </>
                        )}
                        <div className="mt-3 space-y-2">
                            <Btn data-manage variant="yellow" className="w-full justify-center rounded-full" onClick={() => setEditing(selected)}>
                                <Pencil className="size-3.5" />
                                {isOutlet ? 'Edit data akun' : 'Edit data mitra dan tautan peta'}
                            </Btn>
                            {selected.wa ? (
                                <BtnLink href={selected.wa} external variant="outline" className="w-full justify-center rounded-full border-2">
                                    <MessageCircle className="size-3.5" />
                                    WhatsApp mitra
                                </BtnLink>
                            ) : (
                                <p className="text-ink text-center text-[11px]">Isi nomor WhatsApp lewat Edit data untuk menghubungi mitra.</p>
                            )}
                            {actions(selected)}
                            <Btn
                                data-manage
                                variant="outline"
                                className="w-full justify-center rounded-full border-2"
                                onClick={() => router.put(adminUrl(`/master-data/mitra/${selected.id}/arsip`), {}, { preserveScroll: true })}
                            >
                                {selected.archived ? 'Kembalikan dari arsip' : 'Arsipkan mitra'}
                            </Btn>
                        </div>
                        <p className="text-ink mt-3 text-[10px] leading-relaxed">
                            PIN baru ditampilkan sekali ke admin. {isOutlet ? '' : 'Tautan peta dilihat peserta di detail voucher.'}
                        </p>
                    </section>
                )}
            </div>

            {editing && (
                <PartnerDialog
                    partner={editing === 'new' ? null : editing}
                    outletAccount={isOutlet}
                    outlets={freeOutlets}
                    onClose={() => setEditing(null)}
                />
            )}
            {confirmDialog}
        </AdminLayout>
    );
}
