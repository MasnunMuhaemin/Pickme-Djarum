import { BackLink, NoticeSheet } from '@/features/participant/components/ui';
import { useCameraCapture } from '@/hooks/use-camera-capture';
import { browserFingerprint, deviceId } from '@/lib/device';
import { participantUrl } from '@/lib/paths';
import { type QrReader, createQrReader } from '@/lib/qr-reader';
import { Head, Link, useForm } from '@inertiajs/react';
import { Camera, CheckCircle2, ChevronLeft, LoaderCircle, QrCode, RotateCcw } from 'lucide-react';
import { FormEvent, useEffect, useRef, useState } from 'react';

type PackState = 'unreadable' | 'outlet_qr' | 'unknown' | 'wrong_outlet' | 'used' | 'ok';

const PACK_TITLES: Record<Exclude<PackState, 'ok'>, string> = {
    unreadable: 'QR tidak terbaca',
    outlet_qr: 'Ini QR warung',
    unknown: 'QR tidak dikenal',
    wrong_outlet: 'QR untuk warung lain',
    used: 'QR sudah dipakai',
};

/** Isi QR bungkus rokok program selalu memuat "PKR-". */
const isPackQr = (value: string | null) => Boolean(value && value.toUpperCase().includes('PKR-'));

/** Cek QR bungkus ke server (tanpa foto). Token XSRF dari cookie Laravel. */
async function checkPack(code: string | null): Promise<{ state: PackState; message: string }> {
    const token = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
    const response = await fetch(participantUrl('/qr-bungkus'), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ code, device_id: deviceId() }),
    });
    if (response.status === 429) {
        return { state: 'unknown', message: 'Terlalu banyak percobaan. Tunggu sebentar, lalu coba lagi.' };
    }
    if (!response.ok) throw new Error(String(response.status));
    return response.json();
}

/**
 * P5: foto hanya dari kamera langsung, tanpa pilihan galeri (PRD FR-35). Jam watermark adalah jam server saat
 * layar ini dibuka (openedAt); server menandai klaim bila foto diterima terlalu lama setelahnya.
 */
export default function FotoBungkus({
    outlet = 'W07',
    openedAt,
    packRequired = true,
}: {
    outlet?: string;
    openedAt?: string;
    /** Dimatikan admin per warung: cukup foto produk, tanpa scan QR. */
    packRequired?: boolean;
}) {
    const { video, videoRef, cameraOn, cameraError, setCameraError, capture: grab } = useCameraCapture('bungkus.jpg');
    const [preview, setPreview] = useState<string | null>(null);
    const [sendFailed, setSendFailed] = useState(false);
    // QR bungkus rokok wajib: dibaca saat membidik dan saat memotret, diverifikasi server sebelum foto dikirim.
    const reader = useRef<QrReader | null>(null);
    const [liveQr, setLiveQr] = useState<string | null>(null);
    const [verifying, setVerifying] = useState(false);
    const [pack, setPack] = useState<{ state: PackState; message: string } | null>(null);
    const [checkFailed, setCheckFailed] = useState(false);
    // Perangkat yang dipakai saat klaim ikut dikirim untuk mengenali satu HP yang dipakai beberapa akun.
    const form = useForm<{ photo: File | null; outlet: string; device_id: string; browser_fp: string; pack_code: string }>({
        photo: null,
        outlet,
        device_id: deviceId(),
        browser_fp: browserFingerprint(),
        pack_code: '',
    });

    // Baca QR terus selama membidik supaya peserta tahu QR bungkus sudah tertangkap sebelum memotret.
    useEffect(() => {
        if (!packRequired || !cameraOn || preview) return;
        let stopped = false;
        let timer: number | undefined;
        (async () => {
            reader.current ??= await createQrReader();
            if (stopped) return;
            timer = window.setInterval(async () => {
                if (!video.current || video.current.readyState < 2) return;
                const value = await reader.current!(video.current).catch(() => null);
                if (!stopped && value) setLiveQr(value);
            }, 500);
        })();
        return () => {
            stopped = true;
            window.clearInterval(timer);
        };
    }, [packRequired, cameraOn, preview, video]);

    async function capture() {
        if (!video.current) return;
        if (!packRequired) {
            const file = await grab();
            if (!file) return;
            form.setData('photo', file);
            setPreview(URL.createObjectURL(file));
            return;
        }
        reader.current ??= await createQrReader();
        // Bacaan saat membidik dipakai bila itu QR bungkus; selain itu baca seluruh bingkai saat memotret.
        const fromFrame = await reader.current(video.current, 'full').catch(() => null);
        const raw = isPackQr(fromFrame) ? fromFrame : isPackQr(liveQr) ? liveQr : (fromFrame ?? liveQr);
        const file = await grab();
        if (!file) return;
        form.setData('photo', file);
        setPreview(URL.createObjectURL(file));
        await verify(raw);
    }

    async function verify(raw: string | null) {
        setVerifying(true);
        setCheckFailed(false);
        try {
            const result = await checkPack(raw);
            setPack(result);
            form.setData('pack_code', result.state === 'ok' && raw ? raw : '');
        } catch {
            setCheckFailed(true);
        } finally {
            setVerifying(false);
        }
    }

    function retake() {
        setSendFailed(false);
        setCheckFailed(false);
        setPack(null);
        setLiveQr(null);
        form.setData((data) => ({ ...data, photo: null, pack_code: '' }));
        form.clearErrors();
        setPreview(null);
    }

    function submit(e?: FormEvent) {
        e?.preventDefault();
        if (!form.data.photo || (packRequired && !form.data.pack_code)) return;
        setSendFailed(false);
        // Gagal kirim (koneksi putus atau server menolak): popup "Foto belum terkirim".
        let sent = false;
        form.post(participantUrl('/foto'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => (sent = true),
            onFinish: () => !sent && setSendFailed(true),
        });
    }

    const stamp = `${openedAt ?? '--:--:--'} · ${outlet} · KLM····`;

    return (
        <div className="text-cream animate-in fade-in min-h-dvh bg-[#0f0c08] duration-300 motion-reduce:animate-none">
            <Head title="Foto produk" />
            <form
                onSubmit={submit}
                className="relative mx-auto flex h-dvh w-full max-w-[430px] flex-col overflow-y-auto bg-gradient-to-b from-[#4a3a28] via-[#2a2117] to-[#0f0c08] px-5 pt-3 pb-[max(1rem,env(safe-area-inset-bottom))] [scrollbar-gutter:stable_both-edges] md:max-w-[560px]"
            >
                <header className="flex items-center justify-between">
                    <BackLink
                        fallback={participantUrl()}
                        className="text-cream/70 hover:text-cream grid size-10 shrink-0 place-items-center rounded-full bg-white/10 transition hover:bg-white/15"
                    >
                        <ChevronLeft className="size-4" strokeWidth={2.5} />
                    </BackLink>
                </header>

                <h1 className="mt-2 text-[32px] leading-none font-extrabold tracking-tight">Foto produk</h1>
                <p className="mt-1.5 text-[14px] font-semibold text-[#e9d8a6]">Arahkan kamera ke produk</p>

                {/* Warung dari QR terakhir; pindah warung lewat scan ulang. */}
                <div className="mt-2.5 flex items-center justify-between gap-2">
                    <span className="bg-lime text-ink rounded-full px-3 py-1 text-[12px] font-extrabold">Titik {outlet}</span>
                    <Link href={participantUrl('/scan?ganti=1')} className="text-cream text-[12px] font-extrabold underline underline-offset-2">
                        Scan warung lain
                    </Link>
                </div>

                {/* Bingkai bidik: sudut lime, kamera langsung di dalamnya. */}
                <div className="mt-3 flex min-h-[200px] flex-1 items-center justify-center">
                    <div className="relative aspect-[4/5] h-full max-h-[420px] max-w-full">
                        <div className="absolute inset-2 overflow-hidden rounded-2xl">
                            {preview ? (
                                <>
                                    <img src={preview} alt="Pratinjau foto produk" className="size-full object-cover" />
                                    {verifying && (
                                        <div role="status" aria-live="polite" className="absolute inset-0 grid place-items-center bg-black/60">
                                            <span className="flex flex-col items-center gap-2 text-[14px] font-extrabold">
                                                <LoaderCircle className="size-8 animate-spin" aria-hidden />
                                                Memverifikasi QR…
                                            </span>
                                        </div>
                                    )}
                                    {pack?.state === 'ok' && !verifying && (
                                        <div
                                            role="status"
                                            className="bg-lime text-ink absolute inset-x-3 top-3 flex items-center gap-2 rounded-xl px-3 py-2 text-[13px] font-extrabold"
                                        >
                                            <CheckCircle2 className="size-5 shrink-0" aria-hidden />
                                            QR berhasil diverifikasi
                                        </div>
                                    )}
                                </>
                            ) : (
                                <>
                                    <video ref={videoRef} playsInline muted className="size-full object-cover" />
                                    {!cameraOn && (
                                        <div className="absolute inset-0 grid place-items-center">
                                            {/* Ilustrasi bungkus selama kamera disiapkan. */}
                                            <div className="flex h-[62%] w-[52%] flex-col items-center justify-center gap-4 rounded-3xl bg-gradient-to-b from-[#d4b062] via-[#a77c3c] to-[#6e4718] shadow-2xl">
                                                <span className="w-[74%] rounded-xl bg-[#ece4c4]/90 py-2 text-center text-[22px] font-extrabold text-[#6e4718]">
                                                    KLM
                                                </span>
                                                <Camera className="size-8 text-[#ece4c4]/90" />
                                            </div>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>

                        <span className="border-lime absolute top-0 left-0 size-12 rounded-tl-2xl border-t-[5px] border-l-[5px]" />
                        <span className="border-lime absolute top-0 right-0 size-12 rounded-tr-2xl border-t-[5px] border-r-[5px]" />
                        <span className="border-lime absolute bottom-0 left-0 size-12 rounded-bl-2xl border-b-[5px] border-l-[5px]" />
                        <span className="border-lime absolute right-0 bottom-0 size-12 rounded-br-2xl border-r-[5px] border-b-[5px]" />

                        <span className="text-cream absolute bottom-7 left-4 rounded-full bg-black/80 px-2.5 py-1 text-[11px] font-bold tracking-wide">
                            {stamp}
                        </span>
                    </div>
                </div>

                {!preview && packRequired && (
                    <p
                        role="status"
                        aria-live="polite"
                        className={
                            isPackQr(liveQr)
                                ? 'bg-lime text-ink mx-auto mt-3 flex w-fit items-center gap-1.5 rounded-full px-3 py-1 text-[12px] font-extrabold'
                                : 'mx-auto mt-3 flex w-fit items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-[12px] font-bold'
                        }
                    >
                        <QrCode className="size-4" aria-hidden />
                        {isPackQr(liveQr)
                            ? 'QR produk terdeteksi, silakan foto'
                            : liveQr
                              ? 'Itu QR warung. Arahkan ke QR di produk'
                              : 'Pastikan QR di produk ikut terlihat di foto'}
                    </p>
                )}
                <p className="text-cream/60 mt-3 text-center text-[11px]">Kamera tidak terbuka? Buka halaman ini di Chrome atau Safari.</p>

                {form.errors.photo && <p className="mt-3 text-center text-[12px] font-bold text-[#f3a59a]">{form.errors.photo}</p>}

                {/* Tombol bawah: rana sebelum foto; ulangi dan kirim setelah foto. */}
                <div className={preview ? 'flex shrink-0 items-center gap-4 pt-4' : 'flex shrink-0 justify-center pt-4'}>
                    {preview ? (
                        <>
                            <button
                                type="button"
                                onClick={retake}
                                disabled={form.processing}
                                className="border-cream/40 flex h-14 items-center gap-2 rounded-full border px-5 text-[14px] font-extrabold disabled:opacity-50"
                            >
                                <RotateCcw className="size-4" />
                                Ulangi
                            </button>
                            <button
                                type="submit"
                                disabled={!form.data.photo || (packRequired && !form.data.pack_code) || verifying || form.processing}
                                className="bg-lime text-ink h-14 flex-1 rounded-full text-[15px] font-extrabold disabled:opacity-50"
                            >
                                {form.processing ? 'Mengirim...' : verifying ? 'Memverifikasi...' : 'Kirim foto'}
                            </button>
                        </>
                    ) : (
                        <button
                            type="button"
                            onClick={capture}
                            disabled={!cameraOn}
                            aria-label="Ambil foto"
                            className="border-cream relative size-[72px] shrink-0 rounded-full border-[5px] transition active:scale-95 disabled:opacity-50"
                        >
                            {/* Posisi absolut: tepat di tengah di semua browser, termasuk Safari iOS. */}
                            <span className="bg-cream absolute inset-[4px] rounded-full" />
                        </button>
                    )}
                </div>
            </form>

            <NoticeSheet
                open={Boolean(cameraError)}
                onClose={() => setCameraError('')}
                tone="warn"
                icon="!"
                stacked
                title={cameraError === 'unsupported' ? 'Kamera tidak bisa dibuka' : 'Kamera belum diizinkan'}
                text={
                    cameraError === 'unsupported'
                        ? 'Browser ini tidak bisa membuka kamera. Buka halaman ini di Chrome atau Safari, bukan dari dalam Instagram atau WhatsApp.'
                        : 'Aktifkan izin kamera di pengaturan browser, lalu coba lagi.'
                }
                primary={{ label: 'Coba lagi', onClick: () => window.location.reload() }}
                secondary={{ label: 'Kembali ke beranda', href: participantUrl() }}
            />
            <NoticeSheet
                open={Boolean(pack && pack.state !== 'ok')}
                onClose={retake}
                tone="warn"
                icon="!"
                stacked
                title={pack && pack.state !== 'ok' ? PACK_TITLES[pack.state] : ''}
                text={pack?.message ?? ''}
                primary={{ label: 'Foto ulang', onClick: retake }}
            />
            <NoticeSheet
                open={checkFailed}
                onClose={() => setCheckFailed(false)}
                tone="warn"
                icon="!"
                stacked
                title="QR belum bisa diverifikasi"
                text="Periksa koneksi internet, lalu coba lagi."
                primary={{ label: 'Coba lagi', onClick: () => verify(form.data.pack_code || liveQr) }}
                secondary={{ label: 'Foto ulang', onClick: retake }}
            />
            <NoticeSheet
                open={Boolean(form.errors.pack_code)}
                onClose={retake}
                tone="warn"
                icon="!"
                stacked
                title="QR produk ditolak"
                text={form.errors.pack_code ?? ''}
                primary={{ label: 'Foto ulang', onClick: retake }}
            />
            <NoticeSheet
                open={sendFailed && !form.errors.photo && !form.errors.pack_code}
                onClose={() => setSendFailed(false)}
                tone="warn"
                icon="!"
                stacked
                title="Foto belum terkirim"
                text="Periksa koneksi internet, lalu kirim ulang."
                primary={{ label: 'Kirim ulang', onClick: () => submit() }}
                secondary={{ label: 'Ambil ulang', onClick: retake }}
            />
        </div>
    );
}
