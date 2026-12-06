import { saveFile, zipFiles } from '@/features/admin/qr';
import { adminUrl } from '@/lib/paths';

/** Desain voucher KODE UNIK (3000×2250) dan posisi kotak putihnya, dalam piksel desain itu. Gambar dipakai utuh. */
const TEMPLATE = '/images/kode-unik-3000.png';
const BOX = { x: 475, y: 1065, w: 2050, h: 381 };
const DESIGN_WIDTH = 3000;
// Lebar hasil minimal untuk cetak (±18 cm di 300 dpi).
const OUTPUT_WIDTH = 2100;

let template: Promise<HTMLImageElement> | null = null;
function loadTemplate(): Promise<HTMLImageElement> {
    template ??= new Promise((resolve, reject) => {
        const img = new Image();
        img.onload = () => resolve(img);
        img.onerror = () => reject(new Error('Gambar desain voucher tidak bisa dimuat.'));
        img.src = TEMPLATE;
    });
    return template;
}

/** Satu gambar voucher: desain KODE UNIK dengan kode di tengah kotak putih. */
export async function voucherImage(code: string): Promise<Uint8Array> {
    const img = await loadTemplate();
    const width = Math.max(img.naturalWidth, OUTPUT_WIDTH);
    const SCALE = width / DESIGN_WIDTH;
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = Math.round((img.naturalHeight * width) / img.naturalWidth);
    const ctx = canvas.getContext('2d')!;
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    ctx.fillStyle = '#000000';
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.font = `800 ${Math.round(BOX.h * 0.62 * SCALE)}px "Courier New", ui-monospace, monospace`;
    ctx.fillText(code, (BOX.x + BOX.w / 2) * SCALE, (BOX.y + BOX.h / 2 + 10) * SCALE, (BOX.w - 120) * SCALE);
    const blob = await new Promise<Blob>((resolve) => canvas.toBlob((b) => resolve(b!), 'image/png'));
    return new Uint8Array(await blob.arrayBuffer());
}

type Board = { code: string; slots: { position: string; code: string }[] };

/**
 * Unduh gambar voucher kode unik sebagai ZIP: satu PNG per kotak hadiah, nama file "W07-A1-KODE.png".
 * Semua papan: satu folder per warung. Dibuat berurutan supaya memori HP/laptop cukup untuk ratusan gambar.
 */
export async function downloadVoucherImages(titik: string | null): Promise<void> {
    const response = await fetch(adminUrl(`/cetak-voucher/gambar${titik ? `?titik=${titik}` : ''}`), { headers: { Accept: 'application/json' } });
    if (!response.ok) throw new Error(String(response.status));
    const { outlets } = (await response.json()) as { outlets: Board[] };
    const files: { name: string; data: Uint8Array }[] = [];
    for (const board of outlets) {
        for (const slot of board.slots) {
            files.push({
                name: `${titik ? '' : `${board.code}/`}${board.code}-${slot.position}-${slot.code}.png`,
                data: await voucherImage(slot.code),
            });
        }
    }
    if (!files.length) throw new Error('empty');
    saveFile(zipFiles(files), titik ? `voucher-kode-unik-${titik}.zip` : 'voucher-kode-unik-semua.zip');
}
