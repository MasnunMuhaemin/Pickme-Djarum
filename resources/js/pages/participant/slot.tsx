import { NoticeSheet } from '@/features/participant/components/ui';
import { participantUrl } from '@/lib/paths';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';

type Slot = { code: string | null; position: string };
type Claim = { id: number; status: string; claim_code?: string; slot?: Slot | null } | null;
type BoardSlot = { position: string; status: string };

export default function Slot({ claim, board = [] }: { claim?: Claim; board?: BoardSlot[] }) {
    const position = claim?.slot?.position ?? '';
    const [chars, setChars] = useState(['', '', '', '', '', '']);
    const refs = useRef<(HTMLInputElement | null)[]>([]);
    const form = useForm({ code: '' });

    function changeAt(index: number, value: string) {
        const clean = value
            .toUpperCase()
            .replace(/[^A-Z0-9]/g, '')
            .slice(-1);
        const next = [...chars];
        next[index] = clean;
        setChars(next);
        form.setData('code', next.join('').replace(/ /g, ''));
        if (clean && index < 5) refs.current[index + 1]?.focus();
    }

    function keyDownAt(index: number, key: string) {
        if (key === 'Backspace' && !chars[index] && index > 0) refs.current[index - 1]?.focus();
    }

    function submit(e: FormEvent) {
        e.preventDefault();
        form.setData('code', chars.join('').replace(/ /g, ''));
        form.post(participantUrl('/slot'), { preserveScroll: true });
    }

    const error = form.errors.code;
    const boxes = [0, 1, 2, 3, 4, 5];
    // Kode ditolak: popup. "Coba lagi" mengosongkan kotak kode.
    const [errorOpen, setErrorOpen] = useState(false);
    useEffect(() => setErrorOpen(Boolean(error)), [error]);
    const unknownCode = error?.startsWith('Kode tidak dikenal');

    function tryAgain() {
        setErrorOpen(false);
        setChars(['', '', '', '', '', '']);
        form.setData('code', '');
        form.clearErrors('code');
        refs.current[0]?.focus();
    }

    return (
        <div className="bg-cream text-ink min-h-dvh">
            <Head title="Ambil benefit" />
            <div className="mx-auto flex min-h-dvh w-full max-w-[430px] flex-col md:max-w-[720px]">
                <header className="lime-hero px-6 pt-8 pb-14">
                    <h1 className="text-[34px] leading-none font-extrabold tracking-tight text-[#0b0b0b]">Ambil benefit</h1>
                </header>

                <main className="bg-cream relative -mt-7 flex flex-1 flex-col rounded-t-[28px] px-5 pt-5 pb-8">
                    <div className="flex items-center justify-between gap-3">
                        <span className="bg-lime-soft text-ink inline-flex w-fit items-center gap-1 rounded-full px-3 py-1.5 text-[11px] font-bold">
                            <Check className="size-3.5" />
                            Foto terkirim
                        </span>
                        {claim?.claim_code && (
                            <span className="text-right">
                                <span className="text-ink-soft block text-[9px] font-bold tracking-widest uppercase">Kode klaim</span>
                                <span className="font-mono text-[18px] font-extrabold tracking-[0.15em]">{claim.claim_code}</span>
                            </span>
                        )}
                    </div>

                    <div className="mt-5">
                        <div className="grid grid-cols-[16px_repeat(5,1fr)] items-center gap-1.5">
                            <span />
                            {[1, 2, 3, 4, 5].map((n) => (
                                <span key={n} className="text-ink-soft text-center text-[10px] font-bold">
                                    {n}
                                </span>
                            ))}
                            {['A', 'B', 'C', 'D', 'E'].map((row) => (
                                <div key={row} className="contents">
                                    <span className="text-ink-soft text-[10px] font-bold">{row}</span>
                                    {[1, 2, 3, 4, 5].map((col) => {
                                        const slotPosition = `${row}${col}`;
                                        const taken = board.find((s) => s.position === slotPosition)?.status === 'used';
                                        const selected = slotPosition === position;
                                        return (
                                            <div
                                                key={slotPosition}
                                                className={`grid h-11 place-items-center rounded-xl text-[11px] font-extrabold ${
                                                    selected
                                                        ? 'slot-pop bg-lime text-ink z-10 rounded-2xl shadow-[0_12px_28px_-10px_rgba(27,58,26,0.55)]'
                                                        : taken
                                                          ? 'text-lime bg-[#0b0b0b]'
                                                          : 'bg-cream-deep text-ink-soft'
                                                }`}
                                            >
                                                {selected ? (
                                                    <span className="text-center leading-none">
                                                        <span className="block text-[13px]">{slotPosition}</span>
                                                        <span className="mt-0.5 block text-[7px] tracking-[0.12em]">BENEFIT KAMU</span>
                                                    </span>
                                                ) : (
                                                    slotPosition
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            ))}
                        </div>
                        <p className="text-ink mt-4 text-[12px] leading-relaxed">
                            Ambil kartu di kotak {position} di warung, gosok kolom kodenya, lalu masukkan 6 karakter yang muncul.
                        </p>
                    </div>

                    <form onSubmit={submit} className="mt-5">
                        <p className="text-[13px] font-extrabold">Masukkan kode</p>
                        <div className="mt-2 flex justify-between gap-1.5">
                            {boxes.map((i) => (
                                <input
                                    key={i}
                                    ref={(el) => {
                                        refs.current[i] = el;
                                    }}
                                    value={chars[i] ?? ''}
                                    onChange={(e) => changeAt(i, e.target.value)}
                                    onKeyDown={(e) => keyDownAt(i, e.key)}
                                    onFocus={(e) => e.target.select()}
                                    maxLength={1}
                                    aria-label={`Karakter kode ${i + 1}`}
                                    className={`border-ink focus:ring-lime h-14 min-w-0 flex-1 rounded-xl border-2 bg-white text-center font-mono text-xl font-extrabold outline-none focus:ring-2 ${error ? 'border-danger' : ''}`}
                                />
                            ))}
                        </div>
                        <p className="text-ink-soft mt-2 text-[10px] leading-relaxed">
                            Kode 6 karakter dari kolom gosok di kartu. Huruf besar otomatis, spasi dan strip diabaikan.
                        </p>

                        <button
                            type="submit"
                            disabled={form.processing || chars.join('').replace(/ /g, '').length !== 6}
                            className="bg-lime text-ink mt-5 flex h-12 w-full items-center justify-center rounded-full text-[13px] font-extrabold disabled:opacity-50"
                        >
                            {form.processing ? 'Memeriksa...' : 'Kirim kode'}
                        </button>
                    </form>

                    {!claim && (
                        <Link href={participantUrl('/scan')} className="text-ink mt-4 block text-center text-[11px] font-semibold underline">
                            Scan QR dan foto produk dulu
                        </Link>
                    )}
                </main>
            </div>
            <NoticeSheet
                open={errorOpen}
                onClose={tryAgain}
                tone="warn"
                icon="!"
                stacked
                title={unknownCode ? 'Kode tidak dikenal' : 'Kode belum cocok'}
                text={unknownCode ? 'Cek lagi huruf dan angkanya, lalu masukkan ulang kodenya.' : (error ?? '')}
                primary={{ label: 'Coba lagi', onClick: tryAgain }}
            />
        </div>
    );
}
