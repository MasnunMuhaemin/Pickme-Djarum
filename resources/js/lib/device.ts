export function deviceId(): string {
    const key = 'lotre_device_id';
    let id = localStorage.getItem(key);
    if (!id) {
        id = typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : `device-${Date.now()}-${Math.random().toString(36).slice(2)}`;
        localStorage.setItem(key, id);
    }
    return id;
}

/** Hash 53-bit (cyrb53) dua kali dengan benih berbeda → 26 karakter heksadesimal. Tidak butuh HTTPS seperti crypto.subtle. */
function hash(text: string): string {
    const one = (seed: number) => {
        let h1 = 0xdeadbeef ^ seed;
        let h2 = 0x41c6ce57 ^ seed;
        for (let i = 0; i < text.length; i++) {
            const ch = text.charCodeAt(i);
            h1 = Math.imul(h1 ^ ch, 2654435761);
            h2 = Math.imul(h2 ^ ch, 1597334677);
        }
        h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
        h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
        return (4294967296 * (2097151 & h2) + (h1 >>> 0)).toString(16).padStart(14, '0');
    };
    return (one(1) + one(7)).slice(0, 26);
}

/** Gambar canvas: hasil render teks dan bentuk berbeda halus antar GPU, driver, dan font perangkat. */
function canvasSignal(): string {
    try {
        const canvas = document.createElement('canvas');
        canvas.width = 220;
        canvas.height = 40;
        const ctx = canvas.getContext('2d');
        if (!ctx) return 'no-canvas';
        ctx.textBaseline = 'top';
        ctx.font = "16px 'Arial'";
        ctx.fillStyle = '#f60';
        ctx.fillRect(100, 1, 62, 20);
        ctx.fillStyle = '#069';
        ctx.fillText('PICKME warung 🎁 Ωπ', 2, 15);
        ctx.fillStyle = 'rgba(102, 204, 0, 0.7)';
        ctx.fillText('PICKME warung 🎁 Ωπ', 4, 17);
        return canvas.toDataURL();
    } catch {
        return 'canvas-error';
    }
}

/** Nama GPU dari WebGL (bila browser mengizinkan). */
function webglSignal(): string {
    try {
        const gl = document.createElement('canvas').getContext('webgl') as WebGLRenderingContext | null;
        if (!gl) return 'no-webgl';
        const info = gl.getExtension('WEBGL_debug_renderer_info');
        const vendor = info ? gl.getParameter(info.UNMASKED_VENDOR_WEBGL) : gl.getParameter(gl.VENDOR);
        const renderer = info ? gl.getParameter(info.UNMASKED_RENDERER_WEBGL) : gl.getParameter(gl.RENDERER);
        return `${vendor}|${renderer}|${gl.getParameter(gl.MAX_TEXTURE_SIZE)}`;
    } catch {
        return 'webgl-error';
    }
}

let cachedFingerprint: string | null = null;

/**
 * Sidik jari browser: hash dari ciri perangkat (layar, GPU, canvas, zona waktu, bahasa, CPU, memori, layar sentuh).
 * Tetap sama walau cookie/penyimpanan dihapus, mode penyamaran, atau ganti tab. Tidak 100% unik (HP model sama bisa
 * mirip), jadi server memakainya sebagai tanda untuk diperiksa admin, bukan untuk memblokir.
 */
export function browserFingerprint(): string {
    if (cachedFingerprint) return cachedFingerprint;
    const nav = navigator as Navigator & { deviceMemory?: number };
    const parts = [
        `${screen.width}x${screen.height}x${screen.colorDepth}@${window.devicePixelRatio}`,
        Intl.DateTimeFormat().resolvedOptions().timeZone,
        (navigator.languages ?? [navigator.language]).join(','),
        navigator.platform,
        navigator.hardwareConcurrency ?? '',
        nav.deviceMemory ?? '',
        navigator.maxTouchPoints ?? '',
        webglSignal(),
        canvasSignal(),
    ];
    cachedFingerprint = hash(parts.join('||'));
    return cachedFingerprint;
}
