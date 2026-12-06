import QRCode from 'qrcode';
import { useEffect, useState } from 'react';

const options = { errorCorrectionLevel: 'M' as const, margin: 2, width: 720 };

/** Gambar QR untuk alamat titik, dibuat di browser. */
export function QrImage({ value, className }: { value: string; className?: string }) {
    const [src, setSrc] = useState<string | null>(null);

    useEffect(() => {
        QRCode.toDataURL(value, options).then(setSrc);
    }, [value]);

    return src ? <img src={src} alt={`QR ${value}`} className={className} /> : <div className={className} />;
}

/**
 * PNG QR dengan keterangan di bawah kotak QR (mis. nomor, warung, kode), supaya hasil cetak mudah dicocokkan.
 * Tanpa keterangan: hanya QR.
 */
async function qrPng(value: string, caption: string[] = []): Promise<Blob> {
    const qr = document.createElement('canvas');
    await QRCode.toCanvas(qr, value, options);
    const lineHeight = 44;
    const canvas = document.createElement('canvas');
    canvas.width = qr.width;
    canvas.height = qr.height + (caption.length ? caption.length * lineHeight + 24 : 0);
    const ctx = canvas.getContext('2d')!;
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(qr, 0, 0);
    ctx.fillStyle = '#000000';
    ctx.textAlign = 'center';
    caption.forEach((line, i) => {
        // Baris pertama tebal (nomor dan warung), baris berikutnya kode.
        ctx.font = `${i === 0 ? 'bold ' : ''}34px Arial, sans-serif`;
        ctx.fillText(line, canvas.width / 2, qr.height + 8 + lineHeight * (i + 1) - 12, canvas.width - 40);
    });
    return new Promise((resolve) => canvas.toBlob((blob) => resolve(blob!), 'image/png'));
}

export function saveFile(blob: Blob, name: string): void {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
}

/** Unduh QR sebagai PNG, mis. QR-W07.png, dengan keterangan opsional di bawah QR. */
export async function downloadQr(value: string, code: string, caption: string[] = []): Promise<void> {
    saveFile(await qrPng(value, caption), `QR-${code}.png`);
}

const CRC_TABLE = Array.from({ length: 256 }, (_, n) => {
    let c = n;
    for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1;
    return c >>> 0;
});

function crc32(data: Uint8Array): number {
    let crc = 0xffffffff;
    for (let i = 0; i < data.length; i++) crc = CRC_TABLE[(crc ^ data[i]) & 0xff] ^ (crc >>> 8);
    return (crc ^ 0xffffffff) >>> 0;
}

/**
 * ZIP tanpa kompresi (metode "store"): cukup untuk PNG yang sudah terkompresi, tanpa menambah library.
 * shortcut: batas format ZIP biasa (bukan ZIP64), maksimal 65.535 file dan 4 GB; aman untuk ribuan QR.
 */
export function zipFiles(files: { name: string; data: Uint8Array }[]): Blob {
    const encoder = new TextEncoder();
    const parts: Uint8Array[] = [];
    const central: Uint8Array[] = [];
    let offset = 0;
    for (const file of files) {
        const name = encoder.encode(file.name);
        const crc = crc32(file.data);
        const local = new DataView(new ArrayBuffer(30));
        local.setUint32(0, 0x04034b50, true); // tanda header file
        local.setUint16(4, 20, true); // versi minimal
        local.setUint32(14, crc, true);
        local.setUint32(18, file.data.length, true); // ukuran terkompresi = asli (store)
        local.setUint32(22, file.data.length, true);
        local.setUint16(26, name.length, true);
        parts.push(new Uint8Array(local.buffer), name, file.data);

        const entry = new DataView(new ArrayBuffer(46));
        entry.setUint32(0, 0x02014b50, true); // tanda direktori pusat
        entry.setUint16(4, 20, true);
        entry.setUint16(6, 20, true);
        entry.setUint32(16, crc, true);
        entry.setUint32(20, file.data.length, true);
        entry.setUint32(24, file.data.length, true);
        entry.setUint16(28, name.length, true);
        entry.setUint32(42, offset, true);
        central.push(new Uint8Array(entry.buffer), name);
        offset += 30 + name.length + file.data.length;
    }
    const centralSize = central.reduce((sum, part) => sum + part.length, 0);
    const end = new DataView(new ArrayBuffer(22));
    end.setUint32(0, 0x06054b50, true); // akhir direktori pusat
    end.setUint16(8, files.length, true);
    end.setUint16(10, files.length, true);
    end.setUint32(12, centralSize, true);
    end.setUint32(16, offset, true);
    return new Blob([...parts, ...central, new Uint8Array(end.buffer)] as BlobPart[], { type: 'application/zip' });
}

/**
 * Unduh banyak QR sekaligus sebagai satu file ZIP (satu PNG per QR, boleh dalam folder "W07/..."), tanpa membuka tab baru.
 * Dibuat berurutan supaya HP/laptop tidak kehabisan memori untuk ribuan QR.
 */
export async function downloadQrZip(items: { value: string; file: string; caption?: string[] }[], zipName: string): Promise<void> {
    const files: { name: string; data: Uint8Array }[] = [];
    for (const item of items) {
        const png = await qrPng(item.value, item.caption);
        files.push({ name: `${item.file}.png`, data: new Uint8Array(await png.arrayBuffer()) });
    }
    saveFile(zipFiles(files), zipName);
}
