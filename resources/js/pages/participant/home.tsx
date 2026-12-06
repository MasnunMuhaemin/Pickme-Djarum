import { type AuthMode, AuthSheet } from '@/features/participant/components/auth-sheet';
import { NoticeSheet, RejectedCap } from '@/features/participant/components/ui';
import { type CapMark, capSlots, type Reward, STAR, useMysteryReady } from '@/features/participant/rewards';
import ParticipantLayout from '@/layouts/participant-layout';
import { participantUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { CountUp } from '@/pages/participant/kartu';
import { Link, usePage } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import { ArrowRight, Box, Check, ChevronRight, Coffee, Fuel, Gift, MapPin, ScanLine, Trophy, Zap } from 'lucide-react';
import { Fragment, type ReactNode, useEffect, useState } from 'react';

/** Data dari App\Support\RewardPresenter::prize(). */
type Prize = { type: string; title: string; subtitle: string; value: string; remaining: number };
type Area = { id: number; name: string };
type Me = {
    name: string;
    caps: number;
    /** Isi kartu cap berurutan; klaim ditolak memakai satu nomor. */
    cap_trail: CapMark[];
    rank: number | null;
    claims_today: number;
    daily_limit: number;
    last_outlet: string | null;
    mystery: Reward | null;
};

const prizeStyle: Record<string, { icon: LucideIcon; tile: string }> = {
    voucher: { icon: Coffee, tile: 'from-[#dcc3a3] to-[#6b4a33]' },
    token: { icon: Zap, tile: 'from-[#bccfe0] to-[#4f6b86]' },
    merch: { icon: Box, tile: 'from-[#c6dccf] to-[#4d6b57]' },
    bensin: { icon: Fuel, tile: 'from-[#e7c9b4] to-[#8a4f35]' },
};

const steps = ['Beli produk', 'Foto produk', 'Ambil benefit'];

type LastBoard = { code: string; name: string; area: string | null; total: number; used: number; filled: boolean[] } | null;
type Leader = { name: string; caps: number };

export default function Home({
    modal,
    areas = [],
    prizes = [],
    me,
    lastBoard = null,
    leaders = [],
}: {
    modal?: string;
    areas?: Area[];
    prizes?: Prize[];
    me?: Me;
    lastBoard?: LastBoard;
    leaders?: Leader[];
}) {
    if (me) {
        return (
            <ParticipantLayout title="Beranda" nav="beranda">
                <Dashboard me={me} lastBoard={lastBoard} leaders={leaders} />
                <ClaimNotices limit={me.daily_limit} />
            </ParticipantLayout>
        );
    }
    return <Landing modal={modal} areas={areas} prizes={prizes} />;
}

function greeting(hour: number): string {
    if (hour < 11) return 'Pagi';
    if (hour < 15) return 'Siang';
    if (hour < 18) return 'Sore';
    return 'Malam';
}

/**
 * Pemberitahuan saat klaim tidak bisa dilanjutkan (server melempar ke beranda): batas harian, papan penuh, atau
 * program dijeda/klaim gagal.
 */
function ClaimNotices({ limit = 2 }: { limit?: number }) {
    const errors = (usePage().props.errors as Record<string, string> | undefined) ?? {};
    const [notice, setNotice] = useState<'limit' | 'full' | 'claim' | null>(null);
    useEffect(
        () => setNotice(errors.limit ? 'limit' : errors.full ? 'full' : errors.claim ? 'claim' : null),
        [errors.limit, errors.full, errors.claim],
    );
    const close = () => setNotice(null);

    return (
        <>
            <NoticeSheet
                open={notice === 'limit'}
                onClose={close}
                icon={`${limit}/${limit}`}
                title="Batas klaim tercapai"
                text={`Kamu sudah klaim ${limit} kali hari ini. Coba lagi besok.`}
                stacked
                secondary={{ label: 'Mengerti' }}
                primary={{ label: 'Lihat Benefitku', href: participantUrl('/hadiah') }}
            />
            <NoticeSheet
                open={notice === 'full'}
                onClose={close}
                icon="0"
                title="Kartu di warung ini sudah habis"
                text="Semua 25 benefit di warung ini sudah diambil. Coba warung lain."
                stacked
                primary={{ label: 'Mengerti' }}
                secondary={{ label: 'Scan QR warung lain', href: participantUrl('/scan?ganti=1') }}
            />
            <NoticeSheet
                open={notice === 'claim'}
                onClose={close}
                tone="warn"
                icon="!"
                stacked
                title="Belum bisa klaim"
                text={errors.claim ?? ''}
                primary={{ label: 'Mengerti' }}
            />
        </>
    );
}

/** Beranda peserta yang sudah masuk (desain "Siang, Sasa!"): kartu cap, pintasan, dan info program. */
function Dashboard({ me, lastBoard, leaders }: { me: Me; lastBoard: LastBoard; leaders: Leader[] }) {
    const mysteryReady = useMysteryReady(me.mystery);
    const [hour, setHour] = useState(12);
    useEffect(() => setHour(new Date().getHours()), []);
    // Baris cap yang sedang diisi: 1-5, lalu 6-10 setelah mystery gift dibuka.
    const mysteryEnabled = usePage().props.mysteryEnabled as boolean | null;
    const slots = capSlots(me.cap_trail, 5, 10, { won: Boolean(me.mystery), enabled: mysteryEnabled !== false });
    // Desain: satu baris 5 cap. Baris 1-5 sampai mystery gift dibuka, lalu baris 6-10.
    const rowStart = slots.used < 5 || (mysteryReady && slots.giftAt <= 5) ? 0 : 5;

    return (
        <div className="flex flex-1 flex-col">
            <div className="lime-hero relative overflow-hidden rounded-b-[2rem] px-5 pt-5 pb-32 md:px-8">
                <span aria-hidden className="absolute -top-16 -right-16 size-56 rounded-full border-[18px] border-white/15" />
                <img src="/images/logo-pickme.webp" alt="PICK(ME)" className="relative h-14 w-auto md:hidden" />
                <div className="relative mt-2 flex items-center justify-between gap-3">
                    <h1 className="text-[32px] leading-tight font-extrabold tracking-tight text-[#0b0b0b] md:text-[40px]">
                        {greeting(hour)}, {me.name.split(' ')[0]}!
                    </h1>
                    <Link
                        href={participantUrl('/profil')}
                        aria-label="Profil saya"
                        className="text-lime ring-lime grid size-12 shrink-0 place-items-center rounded-full bg-[#0b0b0b] text-[18px] font-extrabold ring-2"
                    >
                        {me.name.trim().charAt(0).toUpperCase()}
                    </Link>
                </div>
                <div className="relative mt-3 flex flex-wrap gap-2 text-[12px] font-bold">
                    {me.last_outlet && (
                        <span className="flex items-center gap-1.5 rounded-full bg-white px-3 py-1.5">
                            <MapPin className="size-3.5" /> Warung terakhir · {me.last_outlet}
                        </span>
                    )}
                    <span className="flex items-center gap-1.5 rounded-full bg-[#6a9a14]/80 px-3 py-1.5 text-[#0b0b0b] shadow-[0_2px_8px_rgba(0,0,0,0.18)]">
                        <Check className="size-3.5" strokeWidth={3} /> Klaim hari ini {me.claims_today}
                        {me.daily_limit > 0 && `/${me.daily_limit}`}
                    </span>
                </div>
            </div>

            {/* Kartu cap menumpuk di batas hijau; hijau header berujung melengkung di bawahnya (desain). */}
            <div className="relative -mt-24 flex-1 px-5 pb-8 md:px-8">
                <div className="md:mx-auto md:w-full md:max-w-[720px]">
                    {/* Kartu cap ringkas */}
                    <Link
                        href={participantUrl('/kartu')}
                        className="text-cream relative block overflow-hidden rounded-[28px] bg-[#0b0b0b] p-5 shadow-[0_18px_40px_-20px_rgba(0,0,0,0.6)]"
                    >
                        {/* Aksen seperti kartu cap di Leaderboard. */}
                        <span aria-hidden className="bg-lime/15 absolute -top-16 -right-12 size-48 rounded-full" />
                        <span aria-hidden className="bg-lime/10 absolute -bottom-16 -left-14 size-36 rounded-full" />
                        <div className="relative flex items-center justify-between">
                            <p className="text-lime text-[11px] font-extrabold tracking-[0.22em] uppercase">Kartu cap</p>
                            <span className="text-cream/60 flex items-center text-[12px]">
                                Lihat kartu <ChevronRight className="size-4" />
                            </span>
                        </div>
                        <div className="relative mt-8 flex items-end justify-between gap-3">
                            <p className="leading-none font-extrabold tracking-tight">
                                <span className="text-[60px] tabular-nums">
                                    <CountUp to={Math.min(me.caps, 10)} />
                                </span>
                                <span className="text-cream/50 text-[24px]">/10</span>
                            </p>
                            {mysteryReady && (
                                <span className="bg-lime text-ink mb-1 rounded-full px-3 py-1.5 text-[12px] font-extrabold">Siap diklaim</span>
                            )}
                        </div>
                        <div className="relative mt-3 grid grid-cols-5 justify-items-center">
                            {Array.from({ length: 5 }, (_, i) => {
                                const number = rowStart + i + 1;
                                const mark = slots.marks[number - 1];
                                if (number === slots.giftAt && mark === 'cap') {
                                    return (
                                        <span
                                            key={number}
                                            className={cn(
                                                // Kado cap ke-5 selalu berdenyut hijau, sebelum maupun sesudah dibuka.
                                                'bg-cream grid size-12 place-items-center rounded-full text-[#0b0b0b] ring-4 ring-[#8fcf3a] motion-safe:animate-[gift-glow_1.8s_ease-in-out_infinite]',
                                            )}
                                        >
                                            <Gift className="size-5" />
                                        </span>
                                    );
                                }
                                if (mark === 'rejected') {
                                    return <RejectedCap key={number} number={number} className="size-12 text-[15px]" />;
                                }
                                if (mark === 'cap') {
                                    return (
                                        <span
                                            key={number}
                                            className="motion-safe:animate-[cap-glow_1.8s_ease-in-out_infinite]"
                                            style={{ animationDelay: `${i * 180}ms` }}
                                        >
                                            <span
                                                className={cn(
                                                    'bg-lime grid size-12 place-items-center motion-safe:animate-[cap-pop_.5s_ease-out_both]',
                                                    STAR,
                                                )}
                                                style={{ animationDelay: `${150 + i * 110}ms` }}
                                            >
                                                <span className="grid size-8 place-items-center rounded-full border-2 border-[#0b0b0b]">
                                                    <Check className="size-3.5 text-[#0b0b0b]" strokeWidth={3} />
                                                </span>
                                            </span>
                                        </span>
                                    );
                                }
                                return (
                                    <span
                                        key={number}
                                        className={cn(
                                            'grid size-12 place-items-center rounded-full border-2 text-[15px] font-extrabold',
                                            number === slots.giftAt ? 'border-lime text-lime' : 'text-cream/45 border-dashed border-white/25',
                                        )}
                                    >
                                        {number === slots.giftAt ? <Gift className="size-5" /> : number}
                                    </span>
                                );
                            })}
                        </div>
                        <p className="text-cream/50 relative mt-4 text-[12px]">
                            {mysteryReady
                                ? 'Mystery gift siap diklaim'
                                : slots.caps < 5
                                  ? `${5 - slots.caps} cap lagi buka mystery gift`
                                  : slots.used < 10
                                    ? `${10 - slots.used} cap lagi kartu penuh`
                                    : 'Kartu penuh'}
                        </p>
                    </Link>
                    {/* Pintasan */}
                    <div className="mt-4 grid grid-cols-3 gap-3">
                        <ShortcutTile
                            href={participantUrl('/scan')}
                            title="Scan QR"
                            text="Klaim produk"
                            icon={ScanLine}
                            className="bg-lime text-ink"
                            iconClass="bg-[#0b0b0b] text-lime"
                            starClass="bg-[#7aa91a]"
                            rings
                        />
                        <ShortcutTile
                            href={participantUrl('/hadiah')}
                            title="Benefitku"
                            text="Voucher & merch"
                            icon={Gift}
                            className="text-cream bg-[#0b0b0b]"
                            iconClass="bg-lime text-[#0b0b0b]"
                            starClass="bg-[#2b3a12]"
                        />
                        <ShortcutTile
                            href={participantUrl('/kartu')}
                            title="Peringkat"
                            text={me.rank ? `Kamu di #${me.rank}` : 'Belum masuk'}
                            icon={Trophy}
                            className="text-ink bg-white"
                            iconClass="bg-[#e3dcb0] text-ink"
                            starClass="bg-lime-soft"
                        />
                    </div>

                    {/* Info program, digeser ke samping */}
                    <div className="mt-6 flex items-center justify-between">
                        <h2 className="text-[18px] font-extrabold tracking-tight text-[#0b0b0b]">Yang lagi seru</h2>
                        <span className="text-ink-soft text-[12px] md:hidden">Geser</span>
                    </div>
                    <div className="-mx-5 mt-3 flex snap-x snap-mandatory scroll-px-5 gap-3 overflow-x-auto px-5 pb-2 [scrollbar-width:none] md:mx-0 md:grid md:grid-cols-2 md:overflow-visible md:px-0 md:pb-0">
                        <PromoCard
                            href={participantUrl('/peta')}
                            tag="Warung PICK(ME)"
                            title="Jajan dekat. Kejutan melekat."
                            cta="Lihat warung"
                            tone="dark"
                            image="/images/banner.webp"
                            art={<BoardDots />}
                        />
                        <PromoCard
                            href={participantUrl('/peta')}
                            tag="Peta"
                            title="Cari warung dan mitra terdekat."
                            cta="Lihat peta"
                            tone="white"
                            art={<MiniMap />}
                        />
                        <PromoCard
                            href={participantUrl('/kartu')}
                            tag="Kartu cap"
                            title="5 cap, mystery gift."
                            cta="Lihat kartu cap"
                            tone="lime"
                            image="/images/design-voucher3.webp"
                        />
                        <PromoCard
                            href={participantUrl('/kartu')}
                            tag="Peringkat"
                            title="10 teratas dapat merchandise limited edition."
                            cta="Lihat peringkat"
                            tone="beige"
                            art={<RankBars />}
                        />
                    </div>

                    {lastBoard && <LastBoardCard board={lastBoard} />}
                    {leaders.length > 0 && <LeaderCard leaders={leaders} />}

                    {/* Penutup beranda: maskot matahari dan slogan. */}
                    <div className="mt-10 mb-4 flex flex-col items-center gap-2 text-center">
                        <img src="/images/pemburu-bulat.webp" alt="" aria-hidden loading="lazy" className="size-20 object-contain" />
                        <p className="text-ink-soft text-[13px] font-bold">Pick me, choose me, love me.</p>
                    </div>
                </div>
            </div>
        </div>
    );
}

/** Warung terakhir (desain): titik 5×5 hadiah terisi, nama warung, dan progres hadiah. */
function LastBoardCard({ board }: { board: NonNullable<LastBoard> }) {
    const left = board.total - board.used;
    return (
        <section className="mt-8">
            <div className="flex items-center justify-between">
                <h2 className="text-[18px] font-extrabold tracking-tight text-[#0b0b0b]">Warung terakhir</h2>
                <Link href={participantUrl('/peta')} className="text-[13px] font-extrabold">
                    Lihat warung
                </Link>
            </div>
            <div className="mt-3 rounded-[1.75rem] bg-white p-5">
                <div className="flex items-center gap-4">
                    <div
                        className="bg-cream grid shrink-0 grid-cols-5 gap-1.5 rounded-2xl p-3"
                        aria-label={`${board.used} dari ${board.total} kotak sudah diambil`}
                    >
                        {board.filled.map((filled, i) => (
                            <span key={i} className={cn('size-3.5 rounded-full', filled ? 'bg-lime' : 'border border-[#b9b08a]')} />
                        ))}
                    </div>
                    <div className="min-w-0 flex-1">
                        <p className="truncate text-[18px] font-extrabold">{board.name}</p>
                        <p className="text-ink-soft truncate text-[13px]">
                            {board.area ? `${board.area} · ` : ''} {board.total} benefit sekali habis
                        </p>
                        <span className="mt-2 block h-2.5 overflow-hidden rounded-full bg-[#e3dcb0]">
                            <span
                                className="bg-lime block h-full rounded-full"
                                style={{ width: `${board.total ? (board.used / board.total) * 100 : 0}%` }}
                            />
                        </span>
                        <p className="mt-1.5 flex justify-between text-[13px] font-extrabold">
                            <span>
                                {board.used} / {board.total} kotak diambil
                            </span>
                            <span className="text-lime-dark">Sisa {left}</span>
                        </p>
                    </div>
                </div>
            </div>
        </section>
    );
}

/** Sedang memimpin (desain): inisial tiga teratas dan pemimpin peringkat. */
function LeaderCard({ leaders }: { leaders: Leader[] }) {
    const top = leaders[0];
    return (
        <Link href={participantUrl('/kartu')} className="mt-4 flex items-center gap-3 rounded-[1.75rem] bg-white p-4">
            <span className="flex shrink-0">
                {leaders.map((l, i) => (
                    <span
                        key={i}
                        className={cn(
                            'text-lime grid size-11 place-items-center rounded-full border-2 border-white bg-[#0b0b0b] text-[15px] font-extrabold',
                            i > 0 && '-ml-3',
                        )}
                    >
                        {l.name.charAt(0).toUpperCase()}
                    </span>
                ))}
            </span>
            <span className="min-w-0 flex-1">
                <span className="text-ink-soft block text-[12px]">Sedang memimpin</span>
                <span className="block truncate text-[18px] font-extrabold">
                    {top.name} · {top.caps} cap
                </span>
            </span>
            <span className="bg-cream grid size-10 shrink-0 place-items-center rounded-full">
                <ChevronRight className="size-4" />
            </span>
        </Link>
    );
}

function ShortcutTile({
    href,
    title,
    text,
    icon: Icon,
    className,
    iconClass,
    starClass,
    rings,
}: {
    href: string;
    title: string;
    text: string;
    icon: LucideIcon;
    className: string;
    iconClass: string;
    /** Warna bintang bergerigi di pojok kanan atas. */
    starClass: string;
    /** Lingkaran bertingkat di pojok kanan atas (kartu Scan QR). */
    rings?: boolean;
}) {
    return (
        <Link
            href={href}
            className={cn(
                'relative flex min-h-[132px] flex-col justify-between overflow-hidden rounded-[26px] p-3.5 transition active:scale-[0.98]',
                className,
            )}
        >
            {rings && (
                <>
                    <span aria-hidden className="border-ink/15 absolute -top-12 -right-12 size-32 rounded-full border-2" />
                    <span aria-hidden className="border-ink/15 absolute -top-6 -right-6 size-20 rounded-full border-2" />
                </>
            )}
            <span aria-hidden className={cn('absolute -top-3 -right-4 size-16', STAR, starClass)} />
            <span className={cn('relative grid size-11 place-items-center rounded-full', iconClass)}>
                <Icon className="size-5" />
            </span>
            <span className="relative mt-4">
                <span className="block text-[17px] leading-tight font-extrabold tracking-tight">{title}</span>
                <span className="mt-0.5 block text-[11.5px] leading-snug opacity-70">{text}</span>
            </span>
        </Link>
    );
}

const PROMO_TONE = {
    dark: { card: 'bg-[#0b0b0b] text-white', tag: 'bg-lime text-[#0b0b0b]', cta: 'text-lime', image: 'opacity-30' },
    white: { card: 'border-lime border-2 bg-white text-[#0b0b0b]', tag: 'text-lime bg-[#0b0b0b]', cta: 'text-[#0b0b0b]', image: '' },
    lime: { card: 'bg-lime text-[#0b0b0b]', tag: 'text-lime bg-[#0b0b0b]', cta: 'text-[#0b0b0b]', image: 'opacity-40 mix-blend-multiply' },
    beige: { card: 'bg-[#e3dcb0] text-[#0b0b0b]', tag: 'bg-[#0b0b0b] text-white', cta: 'text-[#0b0b0b]', image: '' },
} as const;

/** Kartu "Yang lagi seru" (desain): label, judul besar, tautan dengan panah, dan ilustrasi kecil di kanan. */
function PromoCard({
    href,
    tag,
    title,
    cta,
    tone,
    image,
    art,
}: {
    href: string;
    tag: string;
    title: string;
    cta: string;
    tone: keyof typeof PROMO_TONE;
    image?: string;
    art?: ReactNode;
}) {
    const style = PROMO_TONE[tone];
    return (
        <Link
            href={href}
            className={cn('relative flex min-h-[168px] w-[82%] shrink-0 snap-start overflow-hidden rounded-[1.75rem] p-5 md:w-auto', style.card)}
        >
            {image && <img src={image} alt="" aria-hidden loading="lazy" className={cn('absolute inset-0 size-full object-cover', style.image)} />}
            <span className="relative flex min-w-0 flex-1 flex-col">
                <span className={cn('self-start rounded-full px-3 py-1 text-[11px] font-extrabold tracking-wide uppercase', style.tag)}>{tag}</span>
                <span className="mt-3 block max-w-[16ch] text-[19px] leading-[1.18] font-extrabold tracking-tight">{title}</span>
                <span className={cn('mt-auto flex items-center gap-2 pt-4 text-[14px] font-extrabold', style.cta)}>
                    {cta} <ArrowRight className="size-4" />
                </span>
            </span>
            {art && <span className="relative ml-2 flex shrink-0 items-center">{art}</span>}
        </Link>
    );
}

/** Ilustrasi papan: 25 titik, tiga baris atas terisi lime. */
function BoardDots() {
    return (
        <span aria-hidden className="grid grid-cols-5 gap-1.5">
            {Array.from({ length: 25 }, (_, i) => (
                <span key={i} className={cn('size-3 rounded-full', i < 15 ? 'bg-lime' : 'border border-white/70')} />
            ))}
        </span>
    );
}

/** Ilustrasi peta mini: jalan, pin warung lime, kampus oranye, dan mitra hitam. */
function MiniMap() {
    return (
        <svg aria-hidden viewBox="0 0 120 150" className="h-[140px] w-[112px]">
            <rect width="120" height="150" rx="18" fill="#f1eee3" />
            <rect x="72" y="104" width="38" height="36" rx="6" fill="#d6ebb8" />
            <path d="M0 52 L120 34 M0 96 L120 84 M40 0 L52 150 M88 0 L96 150" stroke="#ffffff" strokeWidth="7" />
            {[
                [28, 30],
                [92, 22],
                [24, 106],
                [104, 112],
            ].map(([x, y]) => (
                <circle key={`${x}-${y}`} cx={x} cy={y} r="8" fill="#8fc31f" stroke="#fff" strokeWidth="3" />
            ))}
            <circle cx="62" cy="64" r="11" fill="#f2b134" stroke="#fff" strokeWidth="3" />
            <rect x="92" y="62" width="13" height="13" rx="3" fill="#0b0b0b" stroke="#fff" strokeWidth="2" />
            <rect x="80" y="118" width="13" height="13" rx="3" fill="#0b0b0b" stroke="#fff" strokeWidth="2" />
        </svg>
    );
}

/** Ilustrasi podium peringkat: batang tengah lime paling tinggi. */
function RankBars() {
    return (
        <span aria-hidden className="flex items-end gap-1.5 self-end">
            <span className="h-14 w-7 rounded-t-xl bg-[#0b0b0b]" />
            <span className="bg-lime h-24 w-7 rounded-t-xl" />
            <span className="h-10 w-7 rounded-t-xl bg-[#0b0b0b]" />
        </span>
    );
}

/** Halaman pengenalan program untuk tamu. */
function Landing({ modal, areas = [], prizes = [] }: { modal?: string; areas?: Area[]; prizes?: Prize[] }) {
    const [authMode, setAuthMode] = useState<AuthMode>(modal === 'login' || modal === 'register' ? modal : null);

    function closeAuth() {
        setAuthMode(null);
        if (modal) window.history.replaceState({}, '', participantUrl());
    }

    return (
        <ParticipantLayout title="Beli produk, ambil benefit" nav="beranda">
            {/* Hero: ilustrasi warung sebagai latar penuh, digelapkan ke bawah supaya teks terbaca. */}
            <div className="bg-night relative overflow-hidden px-5 pt-10 pb-16 md:px-8 md:pt-12">
                <img
                    src="/images/banner.webp"
                    alt=""
                    aria-hidden
                    className="pointer-events-none absolute inset-x-0 top-0 h-full w-full object-cover object-top select-none"
                />
                <div className="pointer-events-none absolute inset-0 bg-[linear-gradient(to_bottom,rgba(13,27,21,0)_0%,rgba(13,27,21,0.1)_35%,rgba(13,27,21,0.72)_58%,#0d1b15_80%)]" />
                <div className="relative md:mx-auto md:w-full">
                    <img src="/images/logo-pickme.webp" alt="PICK(ME)" className="relative h-14 w-auto md:h-16" />
                    <span className="bg-lime text-ink relative mt-3 inline-block rounded-full px-3.5 py-1.5 text-[13px] font-extrabold">
                        Scan QR di warung
                    </span>
                    <h1 className="text-cream relative mt-3 text-[40px] leading-[1.02] font-extrabold tracking-tight md:text-[52px]">
                        Beli produk,
                        <br />
                        foto, ambil benefit.
                    </h1>
                    <p className="text-cream/75 relative mt-3 max-w-[340px] text-[14px] leading-snug md:max-w-[460px]">
                        Benefit ditentukan sistem. Isinya tidak terlihat sampai kamu klaim.
                    </p>
                </div>
            </div>

            <div className="bg-cream relative -mt-7 flex flex-1 flex-col rounded-t-[2rem] px-5 pt-6 pb-6 md:px-8 md:pt-8 md:pb-10">
                <div className="flex-1 md:mx-auto md:w-full">
                    <h2 className="text-[18px] font-extrabold tracking-tight text-[#0b0b0b]">Benefit yang bisa kamu dapat</h2>
                    <div className="mt-2 grid gap-x-8" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(min(320px, 100%), 1fr))' }}>
                        {prizes.map((prize) => {
                            const style = prizeStyle[prize.type] ?? { icon: Gift, tile: 'from-[#e9e2bf] to-[#8b8466]' };
                            const Icon = style.icon;
                            return (
                                <div key={prize.type} className="flex items-center gap-4 border-b border-[#e8e1c4] py-3">
                                    <span className={cn('grid size-12 shrink-0 place-items-center rounded-2xl bg-gradient-to-b', style.tile)}>
                                        <Icon className="text-cream/80 size-5" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-[15px] font-extrabold">{prize.title}</p>
                                        <p className="text-ink-soft truncate text-[13px]">
                                            {prize.subtitle} · {prize.remaining > 0 ? `${prize.remaining} benefit tersisa` : 'Habis minggu ini'}
                                        </p>
                                    </div>
                                    <span className="shrink-0 text-[15px] font-extrabold">{prize.value}</span>
                                </div>
                            );
                        })}
                        {prizes.length === 0 && <p className="text-ink-soft py-3 text-[13px] sm:col-span-2">Belum ada warung aktif.</p>}
                    </div>

                    {/* Tiga langkah, dihubungkan garis. */}
                    <div className="mx-auto mt-6 flex max-w-[560px] items-center">
                        {steps.map((step, i) => (
                            <Fragment key={step}>
                                {i > 0 && <span className="mx-3 h-0.5 flex-1 bg-[#e8e1c4]" />}
                                <span className="text-lime grid size-10 shrink-0 place-items-center rounded-full bg-[#0b0b0b] text-[15px] font-extrabold">
                                    {i + 1}
                                </span>
                            </Fragment>
                        ))}
                    </div>
                    <div className="mx-auto mt-2 flex max-w-[560px] justify-between text-[13px] font-extrabold">
                        {steps.map((step, i) => (
                            <span key={step} className={cn(i === 1 && 'text-center', i === 2 && 'text-right')}>
                                {step}
                            </span>
                        ))}
                    </div>
                </div>
            </div>

            <AuthSheet mode={authMode} onClose={closeAuth} onModeChange={setAuthMode} areas={areas} />
            <ClaimNotices />
        </ParticipantLayout>
    );
}
