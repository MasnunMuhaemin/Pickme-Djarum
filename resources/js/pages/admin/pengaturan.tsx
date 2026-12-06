import { Btn, Card, Chip, FieldError, Req, RequiredNote, Table, Td, TextArea, TextInput } from '@/features/admin/ui';
import AdminLayout, { type AdminShared, EmergencyDialog } from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

type Param = { key: string; label: string; unit: string; min: number; max: number; note: string | null; value: number; stored: string };

const fieldKey = (key: string) => key.replace(/\./g, '__');

/** A7 Pengaturan: Tombol darurat dalam bingkai merah di atas, lalu parameter program. Setiap perubahan tercatat. */
export default function Pengaturan({
    fixed,
    parameters,
    paused,
    pauseReason,
    voucherLines,
    openPrizes,
    waTemplates,
    contacts,
}: {
    fixed: { label: string; value: string; stored: string }[];
    parameters: Param[];
    paused: boolean;
    pauseReason: string | null;
    voucherLines: string;
    /** selected null = semua hadiah dibuka. */
    openPrizes: { selected: string[] | null; options: { key: string; label: string; left: number }[] };
    waTemplates: { key: string; label: string; tags: string[]; default: string; text: string }[];
    contacts: { admin_whatsapp: string; whatsapp_group_url: string };
}) {
    const admin = usePage().props.admin as AdminShared;
    const [dialog, setDialog] = useState<'program' | 'outlet' | null>(null);
    const form = useForm<{ values: Record<string, string> }>({
        values: Object.fromEntries(parameters.map((p) => [fieldKey(p.key), String(p.value)])),
    });
    const errors = form.errors as Record<string, string>;
    const lines = useForm({ lines: voucherLines });
    const contact = useForm(contacts);
    const contactDirty = contact.data.admin_whatsapp !== contacts.admin_whatsapp || contact.data.whatsapp_group_url !== contacts.whatsapp_group_url;
    const wa = useForm<{ templates: Record<string, string> }>({ templates: Object.fromEntries(waTemplates.map((t) => [t.key, t.text])) });
    const waDirty = waTemplates.some((t) => wa.data.templates[t.key] !== t.text);
    const prizes = useForm<{ all: boolean; keys: string[] }>({ all: openPrizes.selected === null, keys: openPrizes.selected ?? [] });
    const prizesDirty =
        prizes.data.all !== (openPrizes.selected === null) ||
        (!prizes.data.all && [...prizes.data.keys].sort().join() !== [...(openPrizes.selected ?? [])].sort().join());
    const togglePrize = (key: string) =>
        prizes.setData('keys', prizes.data.keys.includes(key) ? prizes.data.keys.filter((k) => k !== key) : [...prizes.data.keys, key]);
    const dirty = parameters.some((p) => form.data.values[fieldKey(p.key)] !== String(p.value));

    return (
        <AdminLayout active="pengaturan" title="Pengaturan" subtitle="Parameter program · setiap perubahan tercatat di log">
            <section className="rounded-xl border-2 border-[#d0271d] bg-white p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="max-w-xl">
                        <h2 className="text-[13px] font-extrabold text-[#b42318]">Tombol darurat</h2>
                        <p className="text-ink mt-1 text-[12px] leading-relaxed">
                            Jeda memerlukan alasan, konfirmasi dua langkah, dan tercatat di log. Penukaran di mitra tetap berjalan saat jeda.
                        </p>
                        {paused && (
                            <p className="mt-2 text-[12px] font-bold text-[#b42318]">
                                Program sedang dijeda{pauseReason ? `: ${pauseReason}` : ''}. Lanjutkan lewat Tombol Darurat.
                            </p>
                        )}
                    </div>
                    <div className="flex gap-2">
                        <Btn data-manage variant="outline" onClick={() => setDialog('outlet')}>
                            Jeda satu titik
                        </Btn>
                        <Btn data-manage variant="red" onClick={() => setDialog('program')}>
                            Jeda seluruh program
                        </Btn>
                    </div>
                </div>
            </section>

            <Card
                className="mt-4"
                right={
                    <Btn
                        data-manage
                        disabled={!dirty || parameters.some((p) => form.data.values[fieldKey(p.key)] === '') || form.processing}
                        onClick={() => form.post(adminUrl('/pengaturan'), { preserveScroll: true })}
                    >
                        Simpan perubahan
                    </Btn>
                }
                title="Parameter"
            >
                <RequiredNote />
                <Table head={['Parameter', 'Nilai', 'Disimpan di']} className="mt-2">
                    {fixed.map((f) => (
                        <tr key={f.label}>
                            <Td>{f.label}</Td>
                            <Td>{f.value}</Td>
                            <Td className="text-ink">{f.stored}</Td>
                        </tr>
                    ))}
                    {parameters.map((p) => {
                        const key = fieldKey(p.key);
                        return (
                            <tr key={p.key}>
                                <Td>
                                    {p.label}
                                    <Req />
                                    <span className="text-ink block text-[10px]">
                                        {p.unit === 'toggle' ? 'Aktif atau nonaktif' : `Wajib, ${p.min} sampai ${p.max} ${p.unit}`}
                                    </span>
                                </Td>
                                <Td>
                                    <span className="flex flex-wrap items-center gap-2">
                                        {p.unit === 'toggle' ? (
                                            <label className="flex cursor-pointer items-center gap-2 font-bold">
                                                <input
                                                    type="checkbox"
                                                    role="switch"
                                                    checked={form.data.values[key] === '1'}
                                                    onChange={(e) =>
                                                        form.setData('values', { ...form.data.values, [key]: e.target.checked ? '1' : '0' })
                                                    }
                                                    className="accent-ink size-4"
                                                />
                                                {form.data.values[key] === '1' ? 'Aktif' : 'Nonaktif'}
                                            </label>
                                        ) : (
                                            <>
                                                <TextInput
                                                    type="number"
                                                    min={p.min}
                                                    max={p.max}
                                                    value={form.data.values[key]}
                                                    onChange={(e) => form.setData('values', { ...form.data.values, [key]: e.target.value })}
                                                    className="w-20"
                                                />
                                                <span className="text-ink">{p.unit}</span>
                                            </>
                                        )}
                                        {p.note && <Chip tone="yellow">[{p.note}]</Chip>}
                                    </span>
                                    <FieldError message={errors[`values.${key}`]} />
                                </Td>
                                <Td className="text-ink">{p.stored}</Td>
                            </tr>
                        );
                    })}
                </Table>
            </Card>

            <Card
                className="mt-4"
                title="Benefit yang bisa didapat peserta"
                right={
                    <Btn
                        data-manage
                        disabled={!prizesDirty || (!prizes.data.all && prizes.data.keys.length === 0) || prizes.processing}
                        onClick={() => prizes.post(adminUrl('/pengaturan/hadiah-dibuka'), { preserveScroll: true })}
                    >
                        Simpan benefit
                    </Btn>
                }
            >
                <p className="text-ink text-[12px] leading-relaxed">
                    Board fisik tetap 25 kotak. Di sini admin memilih jenis benefit yang sedang dibuka: saat klaim, sistem hanya memilihkan kotak
                    berisi benefit yang dicentang, di semua warung. Kalau benefit yang dibuka sudah habis di sebuah warung, peserta di warung itu
                    belum bisa klaim sampai benefit lain dibuka.
                </p>
                <div className="mt-3 flex flex-wrap gap-2" data-manage-lock>
                    {[
                        [true, 'Semua benefit'],
                        [false, 'Hanya benefit tertentu'],
                    ].map(([value, label]) => (
                        <button
                            key={String(value)}
                            type="button"
                            onClick={() => prizes.setData('all', value as boolean)}
                            className={`h-9 rounded-full border-2 px-4 text-[12px] font-extrabold ${prizes.data.all === value ? 'bg-ink border-ink text-white' : 'border-ink bg-white'}`}
                        >
                            {label as string}
                        </button>
                    ))}
                </div>
                {!prizes.data.all && (
                    <ul className="divide-ink/10 mt-3 divide-y rounded-xl border border-black/10" data-manage-lock>
                        {openPrizes.options.map((o) => (
                            <li key={o.key}>
                                <label className="flex cursor-pointer items-center gap-3 px-3 py-2.5 text-[12px]">
                                    <input
                                        type="checkbox"
                                        checked={prizes.data.keys.includes(o.key)}
                                        onChange={() => togglePrize(o.key)}
                                        className="accent-ink size-4"
                                    />
                                    <span className="flex-1 font-bold">{o.label}</span>
                                    <span className="text-ink">{o.left} kotak belum diklaim</span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}
                <FieldError message={(prizes.errors as Record<string, string>).keys} />
                {openPrizes.selected !== null && (
                    <p className="mt-3 text-[12px] font-bold">
                        Sekarang dibuka:{' '}
                        {openPrizes.options
                            .filter((o) => openPrizes.selected!.includes(o.key))
                            .map((o) => o.label)
                            .join(', ')}
                    </p>
                )}
            </Card>

            <Card
                className="mt-4"
                title="Kontak WhatsApp"
                right={
                    <Btn
                        data-manage
                        disabled={!contactDirty || contact.processing}
                        onClick={() => contact.post(adminUrl('/pengaturan/kontak'), { preserveScroll: true })}
                    >
                        Simpan kontak
                    </Btn>
                }
            >
                <div className="grid gap-4 md:grid-cols-2">
                    <label className="block text-[12px] font-bold">
                        Nomor WhatsApp admin
                        <Req />
                        <TextInput
                            inputMode="numeric"
                            value={contact.data.admin_whatsapp}
                            onChange={(e) => contact.setData('admin_whatsapp', e.target.value.replace(/\D/g, ''))}
                            placeholder="6281234567890"
                            className="mt-1"
                        />
                        <span className="text-ink mt-1 block text-[11px] font-normal">
                            Awalan 62, tanpa + atau spasi. Tujuan tombol bantuan, lupa PIN, dan ubah PIN peserta serta mitra.
                        </span>
                        <FieldError message={contact.errors.admin_whatsapp} />
                    </label>
                    <label className="block text-[12px] font-bold">
                        Link grup WhatsApp peserta
                        <TextInput
                            value={contact.data.whatsapp_group_url}
                            onChange={(e) => contact.setData('whatsapp_group_url', e.target.value.trim())}
                            placeholder="https://chat.whatsapp.com/..."
                            className="mt-1"
                        />
                        <span className="text-ink mt-1 block text-[11px] font-normal">
                            Kartu "Mau dapat update?" di Leaderboard peserta. Kosongkan bila belum ada grup.
                        </span>
                        <FieldError message={contact.errors.whatsapp_group_url} />
                    </label>
                </div>
            </Card>

            <Card
                className="mt-4"
                title="Pesan WhatsApp ke peserta"
                right={
                    <Btn
                        data-manage
                        disabled={!waDirty || wa.processing}
                        onClick={() => wa.post(adminUrl('/pengaturan/pesan-wa'), { preserveScroll: true })}
                    >
                        Simpan pesan
                    </Btn>
                }
            >
                <p className="text-ink text-[12px] leading-relaxed">
                    Teks yang otomatis terisi saat admin menekan tombol WhatsApp ke peserta. Tulisan dalam kurung kurawal, mis. {'{nama}'}, diganti
                    data peserta. Kosongkan untuk kembali ke teks bawaan.
                </p>
                <div className="mt-3 space-y-4">
                    {waTemplates.map((t) => (
                        <div key={t.key}>
                            <label htmlFor={`wa-${t.key}`} className="flex flex-wrap items-center justify-between gap-2 text-[12px] font-bold">
                                {t.label}
                                <span className="text-ink text-[11px] font-normal">Penanda: {t.tags.map((tag) => `{${tag}}`).join(' ')}</span>
                            </label>
                            <TextArea
                                id={`wa-${t.key}`}
                                value={wa.data.templates[t.key] ?? ''}
                                placeholder={t.default}
                                onChange={(e) => wa.setData('templates', { ...wa.data.templates, [t.key]: e.target.value })}
                                className="mt-1 h-24"
                            />
                            {wa.data.templates[t.key] !== t.default && (
                                <button
                                    data-manage
                                    type="button"
                                    onClick={() => wa.setData('templates', { ...wa.data.templates, [t.key]: t.default })}
                                    className="mt-1 text-[11px] font-bold underline underline-offset-2"
                                >
                                    Pakai teks bawaan
                                </button>
                            )}
                        </div>
                    ))}
                </div>
            </Card>

            <Card
                className="mt-4"
                title="Kalimat voucher"
                right={
                    <Btn
                        data-manage
                        disabled={lines.data.lines === voucherLines || lines.processing}
                        onClick={() => lines.post(adminUrl('/pengaturan/kalimat-voucher'), { preserveScroll: true })}
                    >
                        Simpan kalimat
                    </Btn>
                }
            >
                <p className="text-ink text-[12px] leading-relaxed">
                    Kalimat nyeleneh di gambar voucher peserta. Satu kalimat per baris, maksimal 60 karakter. Tiap voucher memakai satu kalimat yang
                    dipilih dari kodenya, jadi voucher yang sama selalu tampil sama.
                </p>
                <label htmlFor="voucher-lines" className="mt-3 block text-[12px] font-bold">
                    Daftar kalimat
                    <Req />
                </label>
                <TextArea
                    id="voucher-lines"
                    value={lines.data.lines}
                    onChange={(e) => lines.setData('lines', e.target.value)}
                    className="mt-1 h-48"
                />
                <FieldError message={lines.errors.lines} />
            </Card>

            {admin && dialog && <EmergencyDialog open onClose={() => setDialog(null)} admin={admin} initialScope={dialog} />}
        </AdminLayout>
    );
}
