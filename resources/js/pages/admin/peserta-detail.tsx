import {
    Btn,
    BtnLink,
    Chip,
    FieldError,
    Hint,
    Modal,
    Phone,
    Req,
    RequiredNote,
    SelectInput,
    Table,
    Td,
    TextArea,
    TextInput,
    Thumb,
    useConfirm,
} from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, KeyRound } from 'lucide-react';
import { useState } from 'react';

type Peserta = {
    id: number;
    name: string;
    whatsapp: string;
    area_id: number;
    area: string | null;
    birth_date: string | null;
    is_student: boolean;
    consent_required: boolean;
    consent_promo: boolean;
    kos_location: string | null;
    wa: string | null;
    caps: number;
    claims: number;
    registered: string | null;
    blocked: string | null;
    blocked_reason: string | null;
    has_device: boolean;
    pin_requested: boolean;
    shared_device: boolean;
};
type Klaim = {
    id: number;
    code: string;
    outlet: string | null;
    outlet_code: string | null;
    slot: string | null;
    at: string | null;
    status: string;
    flags: string[];
    reward: string;
    voucher_code: string | null;
    partner: string | null;
    redeemed_at: string | null;
    proof_url: string | null;
    redemption: string;
};

type Area = { id: number; name: string };
type Devices = {
    locations: { at: string | null; type: string; lat: number | null; lng: number | null; accuracy: number | null }[];
    device_ids: number;
    browsers: number;
    last_seen: string | null;
    linked: { id: number; name: string; whatsapp: string | null; blocked: boolean; level: 'yakin' | 'mirip'; reasons: string[] }[];
};

function PesertaDialog({ peserta, areas, onClose }: { peserta: Peserta; areas: Area[]; onClose: () => void }) {
    const form = useForm({ name: peserta.name, area_id: String(peserta.area_id) });
    return (
        <Modal open onClose={onClose}>
            <h3 className="pr-8 text-[15px] font-extrabold">Ubah data peserta</h3>
            <p className="text-ink mt-1 text-[12px]">
                Nomor WhatsApp dan tanggal lahir tidak bisa diubah admin karena dipakai untuk masuk dan cek usia.
            </p>
            <RequiredNote />
            <div className="mt-3 space-y-3">
                <label className="block text-[11px] font-bold">
                    Nama panggilan
                    <Req />
                    <TextInput value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className="mt-1" />
                    <Hint>Nama yang tampil di peringkat dan halaman peserta.</Hint>
                    <FieldError message={form.errors.name} />
                </label>
                <label className="block text-[11px] font-bold">
                    Area kos
                    <Req />
                    <SelectInput
                        value={form.data.area_id}
                        onChange={(v) => form.setData('area_id', v)}
                        options={areas.map((a) => ({ value: a.id, label: a.name }))}
                        className="mt-1"
                    />
                    <FieldError message={form.errors.area_id} />
                </label>
            </div>
            <div className="mt-4 flex justify-end gap-2">
                <Btn variant="outline" onClick={onClose}>
                    Batal
                </Btn>
                <Btn
                    disabled={!form.data.name.trim() || form.processing}
                    onClick={() => form.put(adminUrl(`/pengguna/peserta/${peserta.id}`), { preserveScroll: true, onSuccess: onClose })}
                >
                    Simpan
                </Btn>
            </div>
        </Modal>
    );
}

function WhatsappDialog({ peserta, onClose }: { peserta: Peserta; onClose: () => void }) {
    const form = useForm({ whatsapp: '' });
    return (
        <Modal open onClose={onClose}>
            <h3 className="pr-8 text-[15px] font-extrabold">Ganti nomor WhatsApp</h3>
            <p className="text-ink mt-1 text-[12px]">
                Nomor lama {peserta.whatsapp} diganti. Peserta harus masuk lagi dengan nomor baru dan PIN yang sama.
            </p>
            <RequiredNote />
            <label className="mt-3 block text-[11px] font-bold">
                Nomor baru
                <Req />
                <TextInput
                    value={form.data.whatsapp}
                    onChange={(e) => form.setData('whatsapp', e.target.value.replace(/\D/g, '').slice(0, 13))}
                    placeholder="08xx"
                    className="mt-1"
                />
                <Hint>Diawali 08, 10 sampai 13 angka, belum terdaftar peserta lain.</Hint>
                <FieldError message={form.errors.whatsapp} />
            </label>
            <div className="mt-4 flex justify-end gap-2">
                <Btn variant="outline" onClick={onClose}>
                    Batal
                </Btn>
                <Btn
                    disabled={!/^08[1-9]\d{7,10}$/.test(form.data.whatsapp) || form.processing}
                    onClick={() => form.put(adminUrl(`/pengguna/peserta/${peserta.id}/whatsapp`), { preserveScroll: true, onSuccess: onClose })}
                >
                    Simpan nomor
                </Btn>
            </div>
        </Modal>
    );
}

function BlockDialog({ peserta, onClose }: { peserta: Peserta; onClose: () => void }) {
    const form = useForm({ reason: '' });
    return (
        <Modal open onClose={onClose} danger>
            <h3 className="pr-8 text-[15px] font-extrabold">Blokir {peserta.name}?</h3>
            <p className="text-ink mt-1 text-[12px]">
                Peserta tidak bisa masuk dan langsung dikeluarkan bila sedang masuk. Benefit yang sudah didapat tetap tercatat.
            </p>
            <RequiredNote />
            <label className="mt-3 block text-[11px] font-bold">
                Alasan blokir
                <Req />
                <TextArea value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} className="mt-1" />
                <Hint>Minimal 5 huruf, mis. foto produk yang sama dipakai berulang. Tercatat di log.</Hint>
                <FieldError message={form.errors.reason} />
            </label>
            <div className="mt-4 flex justify-end gap-2">
                <Btn variant="outline" onClick={onClose}>
                    Batal
                </Btn>
                <Btn
                    variant="red"
                    disabled={form.data.reason.trim().length < 5 || form.processing}
                    onClick={() => form.post(adminUrl(`/pengguna/peserta/${peserta.id}/blokir`), { preserveScroll: true, onSuccess: onClose })}
                >
                    Blokir
                </Btn>
            </div>
        </Modal>
    );
}

/** Detail peserta (halaman penuh): data diri, aksi admin, dan seluruh riwayat klaim. */
export default function PesertaDetail({
    peserta: p,
    history,
    devices,
    areas,
    canAnonymize,
}: {
    peserta: Peserta;
    history: Klaim[];
    devices: Devices;
    areas: Area[];
    canAnonymize: boolean;
}) {
    const [editing, setEditing] = useState(false);
    const [editingWa, setEditingWa] = useState(false);
    const [blocking, setBlocking] = useState(false);
    const [confirm, confirmDialog] = useConfirm();

    const facts: [string, string][] = [
        ['WhatsApp', p.whatsapp || '-'],
        ['Tanggal lahir', p.birth_date ?? '-'],
        ['Area kos', p.area ?? '-'],
        ['Lokasi kos', p.kos_location ?? '-'],
        ['Mahasiswa', p.is_student ? 'Ya' : 'Tidak'],
        ['Persetujuan data', p.consent_required ? 'Ya' : 'Tidak'],
        ['Bersedia menerima promo', p.consent_promo ? 'Ya' : 'Tidak'],
        ['Terdaftar', p.registered ?? '-'],
        ['Perangkat terikat', p.has_device ? 'Ya' : 'Tidak'],
    ];

    return (
        <AdminLayout active="pengguna" title={p.name} subtitle="Detail peserta">
            <Link href={adminUrl('/pengguna?tab=peserta')} className="text-ink hover:text-ink inline-flex items-center gap-1.5 text-[12px] font-bold">
                <ArrowLeft className="size-3.5" />
                Kembali ke daftar peserta
            </Link>

            <div className="mt-3 grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_320px]">
                <section className="rounded-2xl bg-white p-5">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="text-[20px] leading-tight font-extrabold">{p.name}</h2>
                            <Phone value={p.whatsapp} className="text-ink text-[12px]" />
                        </div>
                        <span className="flex flex-wrap gap-1.5">
                            {p.blocked ? <Chip tone="red">Diblokir</Chip> : <Chip tone="green">Aktif</Chip>}
                            {p.pin_requested && <Chip tone="yellow">Minta PIN</Chip>}
                            {p.shared_device && <Chip tone="red">Perangkat ganda</Chip>}
                        </span>
                    </div>
                    {p.blocked && (
                        <p className="mt-3 rounded-xl bg-[#fde0dc] px-3 py-2 text-[12px] text-[#b42318]">
                            Diblokir {p.blocked}
                            {p.blocked_reason ? ` · ${p.blocked_reason}` : ''}
                        </p>
                    )}
                    <div className="mt-4 grid grid-cols-3 gap-2 text-center">
                        {(
                            [
                                [p.claims, 'klaim berhasil'],
                                [p.caps, 'cap'],
                                [history.length, 'total klaim'],
                            ] as const
                        ).map(([v, l]) => (
                            <div key={l} className="bg-cream rounded-xl px-2 py-3">
                                <p className="text-[18px] font-extrabold tabular-nums">{v}</p>
                                <p className="text-ink text-[11px]">{l}</p>
                            </div>
                        ))}
                    </div>
                    <dl className="mt-4 grid grid-cols-1 text-[12px] sm:grid-cols-2 sm:gap-x-8">
                        {facts.map(([label, value]) => (
                            <div key={label} className="border-ink/5 flex justify-between gap-3 border-b py-2">
                                <dt className="text-ink">{label}</dt>
                                <dd className="text-right font-bold">{value}</dd>
                            </div>
                        ))}
                    </dl>
                </section>

                <aside className="h-fit space-y-2 rounded-2xl bg-white p-5">
                    <h3 className="text-[13px] font-extrabold">Aksi</h3>
                    {p.pin_requested && (
                        <p className="rounded-xl bg-[#fff1d6] px-3 py-2 text-[11px] text-[#7a5410]">Peserta meminta bantuan Lupa PIN.</p>
                    )}
                    {p.wa && (
                        <BtnLink href={p.wa} external variant="outline" className="h-10 w-full justify-center rounded-full border-2">
                            Hubungi lewat WhatsApp
                        </BtnLink>
                    )}
                    <Btn data-manage variant="outline" className="h-10 w-full justify-center rounded-full border-2" onClick={() => setEditing(true)}>
                        Ubah data
                    </Btn>
                    <Btn
                        data-manage
                        variant="outline"
                        className="h-10 w-full justify-center rounded-full border-2"
                        onClick={() => setEditingWa(true)}
                    >
                        Ganti nomor WhatsApp
                    </Btn>
                    <Btn
                        data-manage
                        variant="yellow"
                        className="h-10 w-full justify-center rounded-full"
                        onClick={() =>
                            confirm({
                                title: `Buat PIN sementara untuk ${p.name}?`,
                                message:
                                    'PIN lama langsung tidak berlaku. PIN sementara ditampilkan sekali; kirim ke peserta lewat WhatsApp dan minta ganti PIN di Profil.',
                                confirmLabel: 'Buat PIN sementara',
                                onConfirm: () => router.post(adminUrl(`/pengguna/peserta/${p.id}/pin`), {}, { preserveScroll: true }),
                            })
                        }
                    >
                        <KeyRound className="size-4" /> Buat PIN sementara
                    </Btn>
                    {p.has_device && (
                        <Btn
                            data-manage
                            variant="outline"
                            className="h-10 w-full justify-center rounded-full border-2"
                            onClick={() =>
                                confirm({
                                    title: `Lepaskan perangkat ${p.name}?`,
                                    message:
                                        'Pakai ini bila HP rusak atau diganti. Akun lama tetap ada, tetapi perangkat baru bisa dipakai untuk daftar.',
                                    confirmLabel: 'Lepaskan perangkat',
                                    onConfirm: () => router.post(adminUrl(`/pengguna/peserta/${p.id}/lepas-perangkat`), {}, { preserveScroll: true }),
                                })
                            }
                        >
                            Lepaskan perangkat
                        </Btn>
                    )}
                    {p.blocked ? (
                        <Btn
                            data-manage
                            variant="outline"
                            className="h-10 w-full justify-center rounded-full border-2"
                            onClick={() =>
                                confirm({
                                    title: `Buka blokir ${p.name}?`,
                                    message: p.blocked_reason ? `Alasan blokir: ${p.blocked_reason}` : undefined,
                                    confirmLabel: 'Buka blokir',
                                    onConfirm: () => router.post(adminUrl(`/pengguna/peserta/${p.id}/blokir`), {}, { preserveScroll: true }),
                                })
                            }
                        >
                            Buka blokir
                        </Btn>
                    ) : (
                        <Btn
                            data-manage
                            variant="outline"
                            className="h-10 w-full justify-center rounded-full border-2 border-[#d0271d] text-[#b42318]"
                            onClick={() => setBlocking(true)}
                        >
                            Blokir peserta
                        </Btn>
                    )}
                    {canAnonymize && (
                        <Btn
                            data-manage
                            variant="outline"
                            className="h-10 w-full justify-center rounded-full border-2 border-[#d0271d] text-[#b42318]"
                            onClick={() =>
                                confirm({
                                    title: `Anonimkan data ${p.name}?`,
                                    message: 'Nama, nomor, tanggal lahir, dan persetujuan dihapus. Klaim dan benefit tetap tercatat tanpa identitas.',
                                    confirmLabel: 'Anonimkan',
                                    danger: true,
                                    onConfirm: () => router.delete(adminUrl(`/pengguna/peserta/${p.id}/anonim`), { preserveScroll: true }),
                                })
                            }
                        >
                            Anonimkan data
                        </Btn>
                    )}
                </aside>
            </div>

            <section className="mt-4 rounded-2xl bg-white p-5" aria-labelledby="perangkat">
                <h3 id="perangkat" className="text-[14px] font-extrabold">
                    Perangkat
                </h3>
                <p className="text-ink mt-0.5 text-[11px]">
                    {devices.device_ids} perangkat · {devices.browsers} sidik jari browser · terakhir terlihat {devices.last_seen ?? '-'}
                </p>
                {devices.linked.length ? (
                    <>
                        <p className="mt-2 text-[12px]">
                            HP peserta ini juga dipakai akun lain. <b>Yakin</b> berarti ID perangkat sama, atau sidik jari browser dan jaringan sama;
                            klaimnya diberi tanda. <b>Mirip</b> hanya sidik jari browser yang sama (bisa HP dengan model sama), periksa dulu sebelum
                            bertindak.
                        </p>
                        <ul className="divide-ink/5 mt-2 divide-y text-[12px]">
                            {devices.linked.map((o) => (
                                <li key={o.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                    <span className="flex items-center gap-2">
                                        <Chip tone={o.level === 'yakin' ? 'red' : 'yellow'}>{o.level === 'yakin' ? 'Yakin' : 'Mirip'}</Chip>
                                        <Link href={adminUrl(`/pengguna/peserta/${o.id}`)} className="font-bold hover:underline">
                                            {o.name}
                                        </Link>
                                        {o.whatsapp && <Phone value={o.whatsapp} className="text-ink text-[11px]" />}
                                        {o.blocked && <Chip>Diblokir</Chip>}
                                    </span>
                                    <span className="text-ink text-[11px]">{o.reasons.join(' · ')}</span>
                                </li>
                            ))}
                        </ul>
                    </>
                ) : (
                    <p className="text-ink mt-2 text-[12px]">Tidak ada akun lain yang memakai perangkat ini.</p>
                )}
            </section>

            <section className="mt-4 rounded-2xl bg-white p-5" aria-labelledby="lokasi">
                <h3 id="lokasi" className="text-[14px] font-extrabold">
                    Lokasi saat daftar dan masuk
                </h3>
                <p className="text-ink mt-0.5 text-[11px]">10 terakhir. Lokasi masuk hanya ada bila peserta mengizinkan lokasi di browser.</p>
                {devices.locations.length ? (
                    <ul className="divide-ink/10 mt-2 divide-y text-[12px]">
                        {devices.locations.map((l, i) => (
                            <li key={i} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                <span>
                                    <span className="font-bold">{l.type}</span> · {l.at ?? '-'}
                                </span>
                                {l.lat !== null && l.lng !== null ? (
                                    <a
                                        href={`https://www.google.com/maps?q=${l.lat},${l.lng}`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="font-bold underline underline-offset-2"
                                    >
                                        {l.lat.toFixed(5)}, {l.lng.toFixed(5)}
                                        {l.accuracy !== null ? ` (±${l.accuracy} m)` : ''}
                                    </a>
                                ) : (
                                    <span className="text-ink">Tanpa lokasi</span>
                                )}
                            </li>
                        ))}
                    </ul>
                ) : (
                    <p className="text-ink mt-2 text-[12px]">Belum ada catatan.</p>
                )}
            </section>

            <section className="mt-4 rounded-2xl bg-white p-5">
                <h3 className="text-[14px] font-extrabold">Riwayat klaim ({history.length})</h3>
                {history.length ? (
                    <div className="mt-2 overflow-x-auto">
                        <Table
                            head={[
                                'Kode klaim',
                                'Waktu',
                                'Warung',
                                'Kotak',
                                'Benefit',
                                'Kode voucher',
                                'Status benefit',
                                'Mitra penukar',
                                'Foto bukti tukar',
                                'Tanda',
                                'Status',
                            ]}
                        >
                            {history.map((h) => (
                                <tr key={h.id}>
                                    <Td className="font-extrabold">
                                        <Link href={adminUrl(`/semua-klaim?q=${h.code}`)} className="hover:underline">
                                            {h.code}
                                        </Link>
                                    </Td>
                                    <Td className="text-[11px] whitespace-nowrap">{h.at ?? '-'}</Td>
                                    <Td>
                                        {h.outlet_code ? (
                                            <Link href={adminUrl(`/papan/${h.outlet_code}`)} className="hover:underline">
                                                {h.outlet}
                                            </Link>
                                        ) : (
                                            '-'
                                        )}
                                    </Td>
                                    <Td>{h.slot ?? '-'}</Td>
                                    <Td>{h.reward}</Td>
                                    <Td className="font-mono text-[11px]">{h.voucher_code ?? '-'}</Td>
                                    <Td className="text-[11px]">{h.redemption}</Td>
                                    <Td className="text-[11px]">
                                        {h.partner ? (
                                            <>
                                                <span className="block font-bold">{h.partner}</span>
                                                <span className="text-ink whitespace-nowrap">{h.redeemed_at ?? '-'}</span>
                                            </>
                                        ) : (
                                            '-'
                                        )}
                                    </Td>
                                    <Td>
                                        {h.proof_url ? (
                                            <Thumb url={h.proof_url} label="Bukti tukar" />
                                        ) : (
                                            <span className="text-ink text-[11px]">Belum ada</span>
                                        )}
                                    </Td>
                                    <Td className="text-[11px]">{h.flags.join(', ') || '-'}</Td>
                                    <Td>
                                        <Chip tone={h.status === 'approved' ? 'green' : h.status === 'rejected' ? 'red' : 'yellow'}>
                                            {h.status === 'approved' ? 'Berhasil' : h.status === 'rejected' ? 'Ditolak' : 'Diproses'}
                                        </Chip>
                                    </Td>
                                </tr>
                            ))}
                        </Table>
                    </div>
                ) : (
                    <p className="text-ink py-6 text-center text-[12px]">Belum ada klaim.</p>
                )}
            </section>

            {editing && <PesertaDialog peserta={p} areas={areas} onClose={() => setEditing(false)} />}
            {editingWa && <WhatsappDialog peserta={p} onClose={() => setEditingWa(false)} />}
            {blocking && <BlockDialog peserta={p} onClose={() => setBlocking(false)} />}
            {confirmDialog}
        </AdminLayout>
    );
}
