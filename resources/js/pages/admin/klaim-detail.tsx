import { BtnLink, Chip, Phone } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

type Claim = {
    id: number;
    code: string;
    at: string | null;
    participant_id: number;
    participant: string;
    whatsapp: string;
    outlet_code: string | null;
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

const rupiah = (v: number | null) => (v ? `Rp${v.toLocaleString('id-ID')}` : '-');

function Facts({ title, rows }: { title: string; rows: [string, React.ReactNode][] }) {
    return (
        <section className="rounded-2xl bg-white p-5">
            <h3 className="text-[13px] font-extrabold">{title}</h3>
            <dl className="mt-2 text-[12px]">
                {rows.map(([label, value]) => (
                    <div key={label} className="border-ink/5 flex justify-between gap-3 border-b py-2 last:border-b-0">
                        <dt className="text-ink">{label}</dt>
                        <dd className="text-right font-bold">{value}</dd>
                    </div>
                ))}
            </dl>
        </section>
    );
}

function Photo({ url, label, empty }: { url: string | null; label: string; empty: string }) {
    return (
        <section className="rounded-2xl bg-white p-5">
            <h3 className="text-[13px] font-extrabold">{label}</h3>
            {url ? (
                <a href={url} target="_blank" rel="noreferrer" className="mt-2 block" title={`Buka ${label.toLowerCase()} ukuran penuh`}>
                    <img src={url} alt={label} className="bg-cream max-h-[420px] w-full rounded-xl object-contain" />
                    <span className="text-ink mt-1 block text-[11px] font-bold">Klik untuk membuka ukuran penuh</span>
                </a>
            ) : (
                <p className="bg-cream/60 text-ink mt-2 grid h-40 place-items-center rounded-xl text-[12px]">{empty}</p>
            )}
        </section>
    );
}

/** Detail klaim (halaman penuh): data klaim, hadiah dan penukaran, foto bungkus, foto bukti tukar mitra, dan tautan terkait. */
export default function KlaimDetail({ claim: c, statusLabel }: { claim: Claim; statusLabel: string }) {
    return (
        <AdminLayout active="semua-klaim" title={`Klaim ${c.code}`} subtitle="Detail klaim">
            <Link href={adminUrl('/semua-klaim')} className="text-ink hover:text-ink inline-flex items-center gap-1.5 text-[12px] font-bold">
                <ArrowLeft className="size-3.5" />
                Kembali ke semua klaim
            </Link>

            <div className="mt-3 flex flex-wrap items-center gap-2">
                <Chip tone={c.status === 'approved' ? 'green' : c.status === 'rejected' ? 'red' : 'yellow'}>{statusLabel}</Chip>
                {c.flags.map((f) => (
                    <Chip key={f} tone="yellow">
                        {f}
                    </Chip>
                ))}
            </div>

            <div className="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <Facts
                    title="Klaim"
                    rows={[
                        ['Kode klaim', c.code],
                        ['Waktu klaim', c.at ?? '-'],
                        [
                            'Peserta',
                            <Link key="p" href={adminUrl(`/pengguna/peserta/${c.participant_id}`)} className="hover:underline">
                                {c.participant}
                            </Link>,
                        ],
                        ['WhatsApp', <Phone key="wa" value={c.whatsapp} />],
                        [
                            'Warung',
                            c.outlet_code ? (
                                <Link key="w" href={adminUrl(`/papan/${c.outlet_code}`)} className="hover:underline">
                                    {c.outlet}
                                </Link>
                            ) : (
                                c.outlet
                            ),
                        ],
                        ['Kotak', c.slot ?? '-'],
                        ['QR produk', c.pack_code ?? '-'],
                    ]}
                />
                <Facts
                    title="Benefit"
                    rows={[
                        ['Benefit', c.reward],
                        ['Nilai', rupiah(c.value)],
                        ['Kode voucher', c.voucher_code ?? '-'],
                        ['Tanda', c.flags.join(', ') || '-'],
                    ]}
                />
                <Facts
                    title="Penukaran"
                    rows={[
                        [
                            'Mitra penukar',
                            c.partner_id ? (
                                <Link key="m" href={adminUrl(`/pembayaran?mitra=${c.partner_id}`)} className="hover:underline">
                                    {c.partner}
                                </Link>
                            ) : (
                                (c.partner ?? '-')
                            ),
                        ],
                        ['Waktu tukar', c.redeemed_at ?? '-'],
                        ['Foto bukti', c.proof_url ? 'Ada' : 'Belum ada'],
                    ]}
                />
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-2">
                <Photo url={c.proof_url} label="Foto bukti tukar dari mitra" empty="Mitra belum mengunggah foto bukti." />
                <Photo url={c.photo_url} label="Foto produk dari peserta" empty="Tidak ada foto produk." />
            </div>

            <div className="mt-4 flex flex-wrap gap-2">
                <BtnLink href={adminUrl(`/pengguna/peserta/${c.participant_id}`)} variant="outline">
                    Lihat peserta
                </BtnLink>
                {c.outlet_code && (
                    <BtnLink href={adminUrl(`/papan/${c.outlet_code}`)} variant="outline">
                        Lihat board warung
                    </BtnLink>
                )}
                {c.partner_id && (
                    <BtnLink href={adminUrl(`/pembayaran?mitra=${c.partner_id}`)} variant="outline">
                        Lihat mitra
                    </BtnLink>
                )}
                <BtnLink href={adminUrl(`/antrean-foto?q=${c.code}`)} variant="outline">
                    Buka di antrean foto
                </BtnLink>
            </div>
        </AdminLayout>
    );
}
