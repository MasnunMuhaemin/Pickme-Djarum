import { Card, Chip, Empty, ExportButton, Phone, PillTabs, SearchInput, Table, Td, matches } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { useState } from 'react';

type Row = {
    claim_id: number | null;
    participant_id: number | null;
    id: number;
    name: string;
    whatsapp: string;
    partner: string;
    kind: string;
    value: string;
    code: string;
    sent_at: string | null;
    message: string;
    wa: string | null;
};

/** Kirim voucher mitra ke peserta lewat WhatsApp; status terkirim dicatat atas nama admin. */
export default function KirimVoucher({
    tab,
    counts,
    rows,
}: {
    tab: 'semua' | 'perlu' | 'sudah';
    counts: { perlu: number; sudah: number };
    rows: Row[];
}) {
    const [selectedId, setSelectedId] = useState<number | null>(rows[0]?.id ?? null);
    const selected = rows.find((r) => r.id === selectedId) ?? rows[0];
    const [q, setQ] = useState('');
    const [checked, setChecked] = useState<number[]>([]);
    const shown = rows.filter((r) => matches(q, r.name, r.whatsapp, r.code, r.kind, r.partner));
    const unsent = shown.filter((r) => !r.sent_at).map((r) => r.id);
    const toggle = (id: number) => setChecked((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]));

    function send(row: Row) {
        if (row.wa) window.open(row.wa, '_blank', 'noopener');
        router.post(adminUrl(`/kirim-voucher/${row.id}/terkirim`), {}, { preserveScroll: true });
    }

    return (
        <AdminLayout active="kirim-voucher" title="Pemenuhan" subtitle="Voucher mitra ke peserta lewat WhatsApp · yang sudah dikirim tetap tercatat">
            <PillTabs
                active={tab}
                tabs={[
                    { key: 'semua', label: `Semua (${counts.perlu + counts.sudah})`, href: adminUrl('/kirim-voucher') },
                    { key: 'perlu', label: 'Belum dikirim', href: adminUrl('/kirim-voucher?tab=perlu'), count: counts.perlu },
                    { key: 'sudah', label: `Sudah dikirim (${counts.sudah})`, href: adminUrl('/kirim-voucher?tab=sudah') },
                ]}
            />
            <div className="mt-3 flex flex-wrap items-start justify-end gap-3">
                <ExportButton
                    href={adminUrl(
                        `/kirim-voucher/ekspor?${new URLSearchParams(Object.entries({ tab, q }).filter((e) => e[1] && e[1] !== 'semua'))}`,
                    )}
                    count={shown.length}
                    unit="voucher"
                    active={[tab === 'perlu' ? 'tab Belum dikirim' : tab === 'sudah' ? 'tab Sudah dikirim' : null, q && `cari "${q}"`]}
                />
                <ExportButton
                    href={adminUrl('/kirim-voucher/ekspor?semua_jenis=1')}
                    label="Export semua voucher (semua jenis)"
                    note="Semua voucher dari semua jenis (voucher mitra, token, bensin, mystery), tidak mengikuti tab dan pencarian."
                />
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_300px]">
                <Card>
                    <div className="mb-3 flex flex-wrap items-center gap-2">
                        <SearchInput value={q} onChange={setQ} placeholder="Cari nama, nomor, kode, atau voucher" className="flex-1" />
                        <button
                            data-manage
                            type="button"
                            onClick={() => setChecked(checked.length === unsent.length ? [] : unsent)}
                            className="text-[12px] font-extrabold hover:underline"
                        >
                            {checked.length === unsent.length && unsent.length > 0 ? 'Hapus pilihan' : 'Pilih semua'}
                        </button>
                        <button
                            data-manage
                            type="button"
                            disabled={checked.length === 0}
                            onClick={() =>
                                router.post(
                                    adminUrl('/kirim-voucher/banyak'),
                                    { ids: checked },
                                    { preserveScroll: true, onSuccess: () => setChecked([]) },
                                )
                            }
                            className="bg-ink rounded-full px-4 py-2 text-[12px] font-bold text-white disabled:opacity-40"
                        >
                            Tandai {checked.length} terkirim
                        </button>
                    </div>
                    {shown.length ? (
                        <Table head={['', 'Peserta', 'Voucher', 'Nilai', 'Kode', 'Status', 'Aksi']}>
                            {shown.map((row) => (
                                <tr
                                    key={row.id}
                                    onClick={() => setSelectedId(row.id)}
                                    className={cn('cursor-pointer', selected?.id === row.id && 'bg-lime-soft/50')}
                                >
                                    <Td>
                                        <input
                                            data-manage
                                            type="checkbox"
                                            disabled={Boolean(row.sent_at)}
                                            checked={checked.includes(row.id)}
                                            onChange={() => toggle(row.id)}
                                            onClick={(e) => e.stopPropagation()}
                                            aria-label={`Pilih voucher ${row.code}`}
                                        />
                                    </Td>
                                    <Td>
                                        <p className="font-extrabold">
                                            {row.participant_id ? (
                                                <Link href={adminUrl(`/pengguna/peserta/${row.participant_id}`)} className="hover:underline">
                                                    {row.name}
                                                </Link>
                                            ) : (
                                                row.name
                                            )}
                                        </p>
                                        <Phone value={row.whatsapp} className="text-ink text-[10px]" />
                                    </Td>
                                    <Td>
                                        <p className="font-bold">{row.kind}</p>
                                        <p className="text-ink text-[10px]">{row.partner}</p>
                                    </Td>
                                    <Td className="font-bold">{row.value}</Td>
                                    <Td className="font-mono font-bold">
                                        {row.claim_id ? (
                                            <Link href={adminUrl(`/semua-klaim/${row.claim_id}`)} className="hover:underline">
                                                {row.code}
                                            </Link>
                                        ) : (
                                            row.code
                                        )}
                                    </Td>
                                    <Td>
                                        {row.sent_at ? (
                                            <>
                                                <Chip tone="green">Sudah dikirim</Chip>
                                                <span className="text-ink mt-0.5 block text-[10px]">{row.sent_at}</span>
                                            </>
                                        ) : (
                                            <Chip tone="yellow">Belum dikirim</Chip>
                                        )}
                                    </Td>
                                    <Td>
                                        {row.sent_at ? (
                                            <span className="text-ink text-[11px]">Selesai</span>
                                        ) : (
                                            <button
                                                data-manage
                                                type="button"
                                                onClick={(e) => {
                                                    e.stopPropagation();
                                                    send(row);
                                                }}
                                                className="bg-ink inline-flex h-8 items-center rounded-full px-3.5 text-[11px] font-bold whitespace-nowrap text-white"
                                            >
                                                Kirim WhatsApp
                                            </button>
                                        )}
                                    </Td>
                                </tr>
                            ))}
                        </Table>
                    ) : (
                        <Empty>
                            {tab === 'perlu'
                                ? 'Semua voucher sudah dikirim.'
                                : tab === 'sudah'
                                  ? 'Belum ada voucher yang dikirim.'
                                  : 'Belum ada voucher mitra.'}
                        </Empty>
                    )}
                </Card>

                <div className="space-y-3">
                    <Card title={`Pratinjau pesan${selected ? ` (${selected.name})` : ''}`}>
                        {selected ? (
                            <p className="rounded-xl bg-[#e7f7dc] p-3 text-[12px] leading-relaxed whitespace-pre-line">{selected.message}</p>
                        ) : (
                            <p className="text-ink text-[12px]">Pilih baris untuk melihat pesannya.</p>
                        )}
                        <p className="text-ink mt-3 text-[11px] leading-relaxed">
                            Tombol membuka WhatsApp dengan pesan ini sudah terisi. Status berubah ke Terkirim setelah admin menandai kirim, atas nama
                            akun.
                        </p>
                    </Card>
                </div>
            </div>
        </AdminLayout>
    );
}
