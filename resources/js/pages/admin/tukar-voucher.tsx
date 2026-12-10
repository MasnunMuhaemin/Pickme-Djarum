import { Btn, Card, Chip, FieldError, SelectInput, TextInput, useConfirm } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, CheckCircle2, Upload } from 'lucide-react';

type PartnerOption = { id: number; name: string; type: string; status: string };
type Result = {
    id: number;
    code: string;
    status: 'sent' | 'redeemed';
    partner_id: number | null;
    partner: string;
    name: string;
    value: string;
    holder: string;
    redeemed_at: string | null;
    proof_url: string | null;
    can_cancel: boolean;
};

const KINDS: Record<string, string> = { outlet: 'Warung', umum: 'Mitra voucher', kuota: 'Mitra kuota' };

function partnerLabel(p: PartnerOption): string {
    return `${p.name} · ${KINDS[p.type] ?? p.type}${p.status === 'active' ? '' : ' · nonaktif'}`;
}

/** Kartu hasil cek kode: tombol tukar (opsional foto bukti) atau batalkan salah input. */
function ResultCard({ result }: { result: Result }) {
    const [confirm, confirmDialog] = useConfirm();
    const errors = (usePage().props.errors as Record<string, string> | undefined) ?? {};
    const form = useForm<{ mitra: string; kode: string; photo: File | null }>({
        mitra: result.partner_id ? String(result.partner_id) : '',
        kode: result.code,
        photo: null,
    });

    const redeem = () =>
        confirm({
            title: 'Tandai voucher sudah ditukar?',
            message: (
                <>
                    <b>{result.code}</b> · {result.name} · {result.value} di <b>{result.partner}</b>. Penukaran masuk rekap dan
                    pembayaran mitra, serta tercatat di log atas nama akun ini.
                </>
            ),
            confirmLabel: 'Tandai ditukar',
            onConfirm: () => form.post(adminUrl('/mitra/tukar/simpan'), { forceFormData: true, preserveScroll: true }),
        });

    const cancel = () =>
        confirm({
            title: 'Batalkan penukaran ini?',
            message: `${result.code} akan kembali berstatus terkirim dan hilang dari rekap mitra.`,
            confirmLabel: 'Batalkan penukaran',
            danger: true,
            onConfirm: () => router.post(adminUrl(`/mitra/tukar/${result.id}/batal`), { preserveScroll: true }),
        });

    return (
        <Card title="Hasil cek kode">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="text-[16px] font-extrabold">{result.code}</p>
                    <p className="text-ink mt-0.5 text-[12px]">
                        {result.name} · {result.value}
                    </p>
                </div>
                <Chip tone={result.status === 'redeemed' ? 'green' : 'yellow'}>
                    {result.status === 'redeemed' ? 'Sudah ditukar' : 'Siap ditukar'}
                </Chip>
            </div>

            <dl className="divide-ink/5 mt-3 divide-y text-[12px]">
                <div className="flex justify-between gap-3 py-2">
                    <dt className="text-ink">Mitra</dt>
                    <dd className="text-right font-bold">{result.partner}</dd>
                </div>
                <div className="flex justify-between gap-3 py-2">
                    <dt className="text-ink">Peserta</dt>
                    <dd className="text-right font-bold">{result.holder}</dd>
                </div>
                {result.redeemed_at && (
                    <div className="flex justify-between gap-3 py-2">
                        <dt className="text-ink">Ditukar</dt>
                        <dd className="text-right font-bold">{result.redeemed_at}</dd>
                    </div>
                )}
            </dl>

            {result.proof_url && (
                <a href={result.proof_url} target="_blank" rel="noopener noreferrer" className="mt-2 inline-block text-[11px] font-extrabold underline">
                    Lihat foto bukti
                </a>
            )}

            {result.status === 'sent' ? (
                <>
                    <label className="mt-4 block text-[11px] font-bold">
                        Foto bukti (opsional)
                        <span className="text-ink mt-0.5 block text-[10px] font-normal">Foto voucher yang sudah diterima dari mitra.</span>
                        <input
                            type="file"
                            accept="image/*"
                            onChange={(e) => form.setData('photo', e.target.files?.[0] ?? null)}
                            className="border-ink/20 mt-1 block w-full rounded-xl border bg-white p-2 text-[11px] file:mr-2 file:rounded-full file:border-0 file:bg-ink file:px-3 file:py-1 file:text-[10px] file:font-bold file:text-white"
                        />
                    </label>
                    <FieldError message={form.errors.photo ?? errors.photo} />
                    <Btn variant="yellow" className="mt-3 h-10 w-full justify-center" disabled={form.processing} onClick={redeem}>
                        <CheckCircle2 className="size-4" /> Tandai sudah ditukar
                    </Btn>
                </>
            ) : (
                <>
                    <FieldError message={errors.cancel} />
                    {result.can_cancel && (
                        <Btn variant="red" className="mt-3 h-10 w-full justify-center" onClick={cancel}>
                            Batalkan penukaran
                        </Btn>
                    )}
                    {!result.can_cancel && (
                        <p className="text-ink mt-3 text-[11px]">Rekap minggu penukaran ini sudah dibuat. Koreksi lewat menu rekap pembayaran.</p>
                    )}
                </>
            )}
            {confirmDialog}
        </Card>
    );
}

export default function TukarVoucher({ partners, mitra, result }: { partners: PartnerOption[]; mitra: number; result: Result | null }) {
    const lookup = useForm({ mitra: mitra ? String(mitra) : '', kode: '' });

    return (
        <AdminLayout active="pembayaran" title="Tukar voucher mitra" subtitle="Super admin menukar voucher atas nama mitra yang tidak membuka portal.">
            <Link href={adminUrl('/pembayaran')} className="text-ink mb-2 inline-flex items-center gap-1 text-[11px] font-extrabold underline">
                <ArrowLeft className="size-3.5" /> Kembali ke Mitra dan pembayaran
            </Link>

            <div className="grid gap-4 lg:grid-cols-2">
                <Card title="Cek kode voucher">
                    <p className="text-ink text-[12px]">
                        Pilih mitra atau warung yang menerima voucher, lalu isi kode dari peserta. Hanya voucher mitra yang bisa ditukar di sini.
                    </p>
                    <label className="mt-3 block text-[11px] font-bold">
                        Mitra atau warung
                        <SelectInput
                            value={lookup.data.mitra}
                            onChange={(v) => lookup.setData('mitra', v)}
                            options={partners.map((p) => ({ value: String(p.id), label: partnerLabel(p) }))}
                            placeholder="Pilih mitra"
                            className="mt-1"
                        />
                    </label>
                    <FieldError message={lookup.errors.mitra} />
                    <label className="mt-3 block text-[11px] font-bold">
                        Kode voucher
                        <TextInput
                            value={lookup.data.kode}
                            onChange={(e) => lookup.setData('kode', e.target.value.toUpperCase())}
                            placeholder="Mis. KGRXXXXXXXX"
                            className="mt-1"
                        />
                    </label>
                    <FieldError message={lookup.errors.kode} />
                    <Btn
                        className="mt-3 h-10 w-full justify-center"
                        disabled={!lookup.data.mitra || !lookup.data.kode.trim() || lookup.processing}
                        onClick={() => lookup.post(adminUrl('/mitra/tukar/cari'), { preserveScroll: true })}
                    >
                        Cek kode
                    </Btn>
                </Card>

                {result ? (
                    <ResultCard key={`${result.id}-${result.status}`} result={result} />
                ) : (
                    <Card title="Hasil cek kode">
                        <p className="text-ink text-[12px]">Kartu voucher muncul di sini setelah kode dicek.</p>
                        <p className="text-ink mt-2 flex items-center gap-1 text-[10px]">
                            <Upload className="size-3" /> Penukaran masuk rekap mitra dan tidak bisa diulang.
                        </p>
                    </Card>
                )}
            </div>
        </AdminLayout>
    );
}
