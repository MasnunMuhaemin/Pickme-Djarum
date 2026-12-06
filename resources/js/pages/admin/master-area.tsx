import { AddArea, AreaPointDialog } from '@/features/admin/master';
import { Btn, Card, Chip, Empty, SearchInput, Table, Td, matches, useConfirm } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { router } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import { useState } from 'react';

type AreaRow = {
    id: number;
    name: string;
    delivery: boolean;
    active: boolean;
    outlets: number;
    location: string;
    lat: string;
    lng: string;
    radius: string;
};

/** Master data > Area (langkah 1): daftar area kos. Warung memilih area yang dicakupnya; area antar untuk hadiah barang. */
export default function MasterArea({ areas }: { areas: AreaRow[] }) {
    const [pointing, setPointing] = useState<AreaRow | null>(null);
    const [adding, setAdding] = useState(false);
    const [q, setQ] = useState('');
    const [confirm, confirmDialog] = useConfirm();

    return (
        <AdminLayout active="md-area" title="Master data" subtitle="Area kos untuk warung, form daftar peserta, dan alamat benefit.">
            <Card
                title={`${areas.length} area`}
                right={
                    <Btn data-manage onClick={() => setAdding(true)}>
                        Tambah area
                    </Btn>
                }
            >
                <SearchInput value={q} onChange={setQ} placeholder="Cari nama area" className="mb-3" />
                {areas.length ? (
                    <Table head={['Area kos', 'Dicakup warung', 'Antar barang', 'Status', 'Titik dan radius', '']}>
                        {areas
                            .filter((a) => matches(q, a.name))
                            .map((a) => (
                                <tr key={a.id}>
                                    <Td className="font-bold">{a.name}</Td>
                                    <Td>{a.outlets}</Td>
                                    <Td>{a.delivery ? <Chip tone="green">Area antar</Chip> : <Chip>Bukan area antar</Chip>}</Td>
                                    <Td>
                                        <button
                                            type="button"
                                            data-manage-lock
                                            onClick={() => router.post(adminUrl(`/master-data/area/${a.id}/aktif`), {}, { preserveScroll: true })}
                                        >
                                            {a.active ? <Chip tone="green">Aktif</Chip> : <Chip>Nonaktif</Chip>}
                                        </button>
                                    </Td>
                                    <Td>
                                        <button type="button" data-manage-lock onClick={() => setPointing(a)} className="font-bold hover:underline">
                                            {a.location ? (
                                                <Chip tone="green">{a.radius ? `Ada titik · ${a.radius} m` : 'Ada titik · radius belum'}</Chip>
                                            ) : (
                                                <Chip>Atur titik</Chip>
                                            )}
                                        </button>
                                    </Td>
                                    <Td className="text-right">
                                        <Btn data-manage variant="outline" className="mr-2" onClick={() => setPointing(a)}>
                                            Ubah
                                        </Btn>
                                        <Btn
                                            data-manage
                                            variant="outline"
                                            aria-label={`Hapus area ${a.name}`}
                                            className="border-[#d0271d] text-[#b42318]"
                                            onClick={() =>
                                                confirm({
                                                    title: `Hapus area ${a.name}?`,
                                                    message:
                                                        'Area yang masih dipakai warung, peserta, atau mitra tidak bisa dihapus. Titik peta dan data area akan hilang.',
                                                    confirmLabel: 'Hapus area',
                                                    onConfirm: () => router.delete(adminUrl(`/master-data/area/${a.id}`), { preserveScroll: true }),
                                                })
                                            }
                                        >
                                            <Trash2 className="size-4" />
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
