/**
 * Alamat tiap peran. Mode satu domain: /admin/..., /mitra/..., /participant/...; mode subdomain (sipemburu., mitra.,
 * domain utama): tanpa awalan. Awalan dikirim server lewat atribut <html data-*-base> (resources/views/app.blade.php).
 */
const data: DOMStringMap = typeof document !== 'undefined' ? document.documentElement.dataset : {};

const base = (value: string | undefined, fallback: string) => value ?? fallback;
const ADMIN = base(data.adminBase, '/admin');
const MITRA = base(data.mitraBase, '/mitra');
const PARTICIPANT = base(data.participantBase, '/participant');

const join = (prefix: string, path: string) => `${prefix}${path}` || '/';

/** Alamat CMS admin, mis. adminUrl('/pemenuhan'). Tanpa argumen: beranda admin. */
export const adminUrl = (path = '') => join(ADMIN, path);
/** Alamat portal mitra, mis. mitraUrl('/cek'). */
export const mitraUrl = (path = '') => join(MITRA, path);
/** Alamat peserta, mis. participantUrl('/scan'). */
export const participantUrl = (path = '') => join(PARTICIPANT, path);
