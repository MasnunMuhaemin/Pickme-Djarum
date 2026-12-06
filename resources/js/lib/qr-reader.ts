type Detector = new (options: { formats: string[] }) => {
    detect: (source: CanvasImageSource) => Promise<{ rawValue: string }[]>;
};

/** Pembaca QR dari video kamera: 'center' = potongan tengah (cepat, untuk membaca terus), 'full' = seluruh bingkai. */
export type QrReader = (source: HTMLVideoElement, mode?: 'center' | 'full') => Promise<string | null>;

/**
 * BarcodeDetector hanya ada di sebagian browser dan di sebagian HP Android ada tetapi tidak membaca, jadi jsQR selalu
 * dipakai sebagai pembaca cadangan untuk setiap bingkai.
 */
export async function createQrReader(): Promise<QrReader> {
    const Native = (window as unknown as { BarcodeDetector?: Detector }).BarcodeDetector;
    let detector: InstanceType<Detector> | null = null;
    try {
        detector = Native ? new Native({ formats: ['qr_code'] }) : null;
    } catch {
        detector = null;
    }
    const jsQR = (await import('jsqr')).default;
    const canvas = document.createElement('canvas');
    const ctx = canvas.getContext('2d', { willReadFrequently: true });

    return async (source, mode = 'center') => {
        if (detector) {
            try {
                const codes = await detector.detect(source);
                if (codes[0]?.rawValue) return codes[0].rawValue;
            } catch {
                detector = null;
            }
        }
        if (!ctx || !source.videoWidth) return null;
        if (mode === 'center') {
            // Bagian tengah bingkai (area bidik), maksimal 800 px: QR tetap cukup besar walau kamera beresolusi tinggi.
            const side = Math.min(source.videoWidth, source.videoHeight);
            const size = Math.min(800, side);
            canvas.width = size;
            canvas.height = size;
            ctx.drawImage(source, (source.videoWidth - side) / 2, (source.videoHeight - side) / 2, side, side, 0, 0, size, size);
        } else {
            // Seluruh bingkai, maksimal 1600 px: QR di pinggir foto tetap terbaca.
            const scale = Math.min(1, 1600 / Math.max(source.videoWidth, source.videoHeight));
            canvas.width = Math.round(source.videoWidth * scale);
            canvas.height = Math.round(source.videoHeight * scale);
            ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
        }
        const image = ctx.getImageData(0, 0, canvas.width, canvas.height);
        return jsQR(image.data, canvas.width, canvas.height, { inversionAttempts: 'attemptBoth' })?.data ?? null;
    };
}
