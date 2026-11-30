import { AddArea, AreaPointDialog } from '@/features/admin/master';
import { Btn, Card, Chip, Empty, SearchInput, Table, Td, matches, useConfirm } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { router } from '@inertiajs/react';
import { useState } from 'react';

type AreaRow = { id: number; name: string; delivery: boolean; outlets: number; location: string };

/** Master data > Area (langkah 1): daftar area kos. Warung memilih area yang dicakupnya; area antar untuk hadiah barang. */
export default function MasterArea({ areas }: { areas: AreaRow[] }) {
    const [pointing, setPointing] = useState<AreaRow | null>(null);
    const [adding, setAdding] = useState(false);
    const [q, setQ] = useState('');
    const [confirm, confirmDialog] = useConfirm();

    return (
        <AdminLayout active="md-area" title="Master data" subtitle="Area kos untuk warung, form daftar peserta, dan alamat hadiah.">
            <Card title={`${areas.length} area`} right={<Btn onClick={() => setAdding(true)}>Tambah area</Btn>}>
                <SearchInput value={q} onChange={setQ} placeholder="Cari nama area" className="mb-3" />
                {areas.length ? (
                    <Table head={['Area kos', 'Dicakup warung', 'Antar hadiah barang', 'Titik peta', '']}>
                        {areas
                            .filter((a) => matches(q, a.name))
                            .map((a) => (
                                <tr key={a.id}>
                                    <Td className="font-bold">{a.name}</Td>
                                    <Td>{a.outlets}</Td>
                                    <Td>{a.delivery ? <Chip tone="green">Area antar</Chip> : <Chip>Bukan area antar</Chip>}</Td>
                                    <Td>
                                        <button type="button" onClick={() => setPointing(a)} className="font-bold hover:underline">
                                            {a.location ? <Chip tone="green">Ada titik</Chip> : <Chip>Atur titik</Chip>}
                                        </button>
                                    </Td>
                                    <Td className="text-right">
                                        <Btn
                                            variant="outline"
                                            onClick={() =>
                                                confirm({
                                                    title: a.delivery ? `Hapus ${a.name} dari area antar?` : `Jadikan ${a.name} area antar?`,
                                                    message: a.delivery
                                                        ? 'Hadiah barang tidak lagi diantar ke alamat di area ini.'
                                                        : 'Hadiah barang bisa diantar ke alamat di area ini.',
                                                    confirmLabel: 'Simpan',
                                                    onConfirm: () =>
                                                        router.post(`/admin/master-data/area/${a.id}/antar`, {}, { preserveScroll: true }),
                                                })
                                            }
                                        >
                                            {a.delivery ? 'Hapus dari area antar' : 'Jadikan area antar'}
                                        </Btn>
                                    </Td>
                                </tr>
                            ))}
                    </Table>
                ) : (
                    <Empty>Belum ada area.</Empty>
                )}
            </Card>

            {adding && <AddArea onClose={() => setAdding(false)} />}
            {confirmDialog}
            {pointing && <AreaPointDialog area={pointing} onClose={() => setPointing(null)} />}
        </AdminLayout>
    );
}
