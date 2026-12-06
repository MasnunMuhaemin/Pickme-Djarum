import {
    Btn,
    Card,
    Chip,
    Empty,
    ExportButton,
    FieldError,
    Hint,
    Modal,
    Opt,
    Phone,
    PillTabs,
    Req,
    RequiredNote,
    SelectInput,
    Table,
    TableSteps,
    Td,
    TextInput,
    nextSort,
    sortText,
    useConfirm,
} from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { router, useForm, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { type FormEvent, useState } from 'react';

const PESERTA_SORT: Record<string, string> = {
    name: 'Nama',
    birth_date: 'Tgl lahir',
    area: 'Area',
    registered: 'Daftar',
    claims: 'Klaim',
    caps: 'Cap',
};

type Filters = { area: string; status: string; mahasiswa: string; promo: string; perangkat: string; sort: string; dir: string };
type Area = { id: number; name: string };

type Admin = {
    id: number;
    name: string;
    email: string;
    active: boolean;
    role: string;
    role_label: string;
    created: string | null;
    access: { open: string[]; edit: string[]; export: boolean; wa: boolean };
};
type Menu = { key: string; label: string; edit: string | null };
type Peserta = {
    id: number;
    name: string;
    whatsapp: string;
    area_id: number;
    area: string | null;
    birth_date: string | null;
    is_student: boolean;
    consent_required: boolean;
    consent_promo: boolean;
    kos_location: string | null;
    wa: string | null;
    caps: number;
    claims: number;
    registered: string | null;
    blocked: string | null;
    blocked_reason: string | null;
    has_device: boolean;
    pin_requested: boolean;
    /** Memakai HP yang sama dengan akun lain (ID perangkat, atau sidik jari browser + jaringan sama). */
    shared_device: boolean;
};

/** Daftar peserta: cari nama atau nomor; klik baris untuk membuka halaman detail peserta. */
function PesertaPanel({
    participants,
    total,
    search,
    q,
    setQ,
    find,
    filters,
    areas,
    apply,
}: {
    participants: Peserta[];
    total: number;
    search: string;
    q: string;
    setQ: (v: string) => void;
    find: (e: FormEvent) => void;
    filters: Filters;
    areas: Area[];
    apply: (next: Partial<Filters>) => void;
}) {
    const open = (id: number) => router.visit(adminUrl(`/pengguna/peserta/${id}`));
    const sort = filters.sort ? { key: filters.sort, dir: filters.dir === 'asc' ? ('asc' as const) : ('desc' as const) } : null;

    return (
        <section className="mt-4 rounded-2xl bg-white p-4">
            <form onSubmit={find} className="mb-3 flex max-w-md gap-2">
                <TextInput value={q} onChange={(e) => setQ(e.target.value)} placeholder="Cari nama atau nomor WhatsApp" />
                <Btn type="submit" variant="outline">
                    <Search className="size-3.5" />
                    Cari
                </Btn>
            </form>
            <div className="mb-3 flex flex-wrap gap-2">
                <SelectInput
                    value={filters.area}
                    onChange={(v) => apply({ area: v })}
                    placeholder="Semua area"
                    options={areas.map((a) => ({ value: String(a.id), label: a.name }))}
                    className="w-44"
                />
                <SelectInput
                    value={filters.status}
                    onChange={(v) => apply({ status: v })}
                    placeholder="Semua status"
                    options={[
                        { value: 'aktif', label: 'Aktif' },
                        { value: 'diblokir', label: 'Diblokir' },
                    ]}
                    className="w-44"
                />
                <SelectInput
                    value={filters.mahasiswa}
                    onChange={(v) => apply({ mahasiswa: v })}
                    placeholder="Mahasiswa: semua"
                    options={[
                        { value: 'ya', label: 'Mahasiswa: ya' },
                        { value: 'tidak', label: 'Mahasiswa: tidak' },
                    ]}
                    className="w-44"
                />
                <SelectInput
                    value={filters.promo}
                    onChange={(v) => apply({ promo: v })}
                    placeholder="Promo: semua"
                    options={[
                        { value: 'ya', label: 'Setuju promo' },
                        { value: 'tidak', label: 'Tidak setuju promo' },
                    ]}
                    className="w-44"
                />
                <SelectInput
                    value={filters.perangkat}
                    onChange={(v) => apply({ perangkat: v })}
                    placeholder="Perangkat: semua"
                    options={[{ value: 'ganda', label: 'Perangkat ganda' }]}
                    className="w-44"
                />
            </div>
            <TableSteps />
            <p className="text-ink mb-1 text-[11px] font-bold">{total} peserta</p>
            <div className="overflow-x-auto">
                <Table
                    head={[
                        'Nama',
                        'WhatsApp',
                        'Tgl lahir',
                        'Area',
                        'Lokasi kos',
                        'Mahasiswa',
                        'Persetujuan',
                        'Promo',
                        'Daftar',
                        'Klaim',
                        'Cap',
                        'Status',
                    ]}
                    sortKeys={['name', null, 'birth_date', 'area', null, null, null, null, 'registered', 'claims', 'caps', null]}
                    sort={sort}
                    onSort={(key) => {
                        const next = nextSort(sort, key);
                        apply({ sort: next.key, dir: next.dir });
                    }}
                >
                    {participants.map((x) => (
                        <tr
                            key={x.id}
                            tabIndex={0}
                            aria-label={`Buka detail peserta ${x.name}`}
                            onClick={() => open(x.id)}
                            onKeyDown={(e) => e.key === 'Enter' && open(x.id)}
                            className="hover:bg-cream/60 focus-visible:bg-lime-soft cursor-pointer outline-none"
                        >
                            <Td className="font-bold">{x.name}</Td>
                            <Td>
                                <Phone value={x.whatsapp} className="text-[11px]" />
                            </Td>
                            <Td>{x.birth_date ?? '-'}</Td>
                            <Td>{x.area ?? '-'}</Td>
                            <Td className="text-[11px]">{x.kos_location ?? '-'}</Td>
                            <Td>{x.is_student ? 'Ya' : 'Tidak'}</Td>
                            <Td>{x.consent_required ? <Chip tone="green">Ya</Chip> : <Chip>Tidak</Chip>}</Td>
                            <Td>{x.consent_promo ? 'Ya' : 'Tidak'}</Td>
                            <Td className="text-[11px]">{x.registered ?? '-'}</Td>
                            <Td>{x.claims}</Td>
                            <Td>{x.caps}</Td>
                            <Td>
                                <span className="flex flex-col items-start gap-1">
                                    {x.blocked ? <Chip tone="red">Diblokir</Chip> : <Chip tone="green">Aktif</Chip>}
                                    {x.pin_requested && <Chip tone="yellow">Minta PIN</Chip>}
                                    {x.shared_device && <Chip tone="red">Perangkat ganda</Chip>}
                                </span>
                            </Td>
                        </tr>
                    ))}
                </Table>
            </div>
            {participants.length === 0 && <Empty>{search ? `Tidak ada peserta dengan "${search}".` : 'Belum ada peserta.'}</Empty>}
            <p className="text-ink mt-3 text-[11px]">
                Peserta mendaftar sendiri lewat webapp (persetujuan data dan cek usia), jadi tidak bisa ditambahkan dari admin.
            </p>
        </section>
    );
}

type Access = Admin['access'];

/** Ringkasan izin di tabel akun: jumlah menu dibuka dan yang bisa diubah. */
function AccessSummary({ access, total }: { access: Access; total: number }) {
    return (
        <Chip tone={access.open.length < total || access.edit.length === 0 ? 'yellow' : 'green'}>
            {access.open.length}/{total} menu · {access.edit.length ? `${access.edit.length} bisa diubah` : 'lihat saja'}
        </Chip>
    );
}

/** Izin per menu untuk peran Admin: Buka (menu tampil) dan Ubah (aksinya bisa dipakai), ditambah export dan nomor WA. */
function AccessFields({ menus, value, onChange }: { menus: Menu[]; value: Access; onChange: (value: Access) => void }) {
    const toggle = (list: string[], key: string, on: boolean) => (on ? [...new Set([...list, key])] : list.filter((k) => k !== key));
    const all = menus.map((m) => m.key);
    const editable = menus.filter((m) => m.edit).map((m) => m.key);
    return (
        <fieldset className="text-[11px]">
            <legend className="font-bold">Akses menu</legend>
            <Hint>
                <b>Buka</b>: menu tampil dan datanya bisa dilihat. <b>Ubah</b>: tombol aksi di menu itu bisa dipakai. Tanpa centang Buka, menu hilang
                dan alamatnya ditolak. Beranda selalu terbuka.
            </Hint>
            <div className="mt-2 flex flex-wrap gap-2">
                <Btn variant="outline" onClick={() => onChange({ open: all, edit: editable, export: true, wa: true })}>
                    Centang semua
                </Btn>
                <Btn variant="outline" onClick={() => onChange({ open: all, edit: [], export: false, wa: false })}>
                    Hanya lihat semua
                </Btn>
            </div>
            <div className="mt-2 max-h-[45vh] overflow-y-auto rounded-xl border border-[#e8e1c4]">
                <table className="w-full text-left">
                    <thead className="bg-cream sticky top-0">
                        <tr>
                            <th className="px-2 py-1.5 font-bold">Menu</th>
                            <th className="px-2 py-1.5 text-center font-bold">Buka</th>
                            <th className="px-2 py-1.5 text-center font-bold">Ubah</th>
                        </tr>
                    </thead>
                    <tbody>
                        {menus.map((m) => {
                            const open = value.open.includes(m.key);
                            return (
                                <tr key={m.key} className="border-t border-[#e8e1c4] align-top">
                                    <td className="px-2 py-1.5">
                                        <span className="font-bold">{m.label}</span>
                                        <span className="block">{m.edit ? `Ubah: ${m.edit}` : 'Hanya untuk dilihat'}</span>
                                    </td>
                                    <td className="px-2 py-1.5 text-center">
                                        <input
                                            type="checkbox"
                                            aria-label={`Buka ${m.label}`}
                                            className="size-4 accent-[#0b0b0b]"
                                            checked={open}
                                            onChange={(e) =>
                                                onChange({
                                                    ...value,
                                                    open: toggle(value.open, m.key, e.target.checked),
                                                    edit: e.target.checked ? value.edit : toggle(value.edit, m.key, false),
                                                })
                                            }
                                        />
                                    </td>
                                    <td className="px-2 py-1.5 text-center">
                                        {m.edit ? (
                                            <input
                                                type="checkbox"
                                                aria-label={`Ubah ${m.label}`}
                                                className="size-4 accent-[#0b0b0b] disabled:opacity-30"
                                                disabled={!open}
                                                checked={open && value.edit.includes(m.key)}
                                                onChange={(e) => onChange({ ...value, edit: toggle(value.edit, m.key, e.target.checked) })}
                                            />
                                        ) : (
                                            '–'
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            <p className="mt-3 font-bold">Lainnya</p>
            <label className="mt-1 flex items-start gap-2">
                <input
                    type="checkbox"
                    className="mt-0.5 size-4 accent-[#0b0b0b]"
                    checked={value.export}
                    onChange={(e) => onChange({ ...value, export: e.target.checked })}
                />
                <span>
                    <b>Export CSV</b>: unduh data dari menu yang bisa dibuka.
                </span>
            </label>
            <label className="mt-1 flex items-start gap-2">
                <input
                    type="checkbox"
                    className="mt-0.5 size-4 accent-[#0b0b0b]"
                    checked={value.wa}
                    onChange={(e) => onChange({ ...value, wa: e.target.checked })}
                />
                <span>
                    <b>Nomor WhatsApp peserta lengkap</b>: tanpa centang, nomor disamarkan.
                </span>
            </label>
        </fieldset>
    );
}

/** Tambah atau ubah akun admin. Kata sandi wajib saat menambah, opsional saat mengubah. */
function AdminDialog({ admin, myRole, menus, onClose }: { admin: Admin | null; myRole: string; menus: Menu[]; onClose: () => void }) {
    const full: Access = { open: menus.map((m) => m.key), edit: menus.filter((m) => m.edit).map((m) => m.key), export: true, wa: true };
    const form = useForm({
        name: admin?.name ?? '',
        email: admin?.email ?? '',
        password: '',
        // Viewer lama tampil sebagai Admin dengan izin "lihat saja" yang sudah tersimpan.
        role: admin?.role === 'super_admin' ? 'super_admin' : 'operator',
        access: admin?.access ?? full,
    });
    const valid = form.data.name.trim() && form.data.email.includes('@') && (admin ? true : form.data.password.length >= 8);

    function save() {
        const opts = { preserveScroll: true, onSuccess: onClose };
        if (admin) form.put(adminUrl(`/pengguna/admin/${admin.id}`), opts);
        else form.post(adminUrl('/pengguna/admin'), opts);
    }

    return (
        <Modal open onClose={onClose} width="max-w-2xl">
            <h3 className="pr-8 text-[15px] font-extrabold">{admin ? `Ubah admin ${admin.name}` : 'Tambah admin'}</h3>
            <RequiredNote />
            <div className="mt-3 space-y-3">
                <label className="block text-[11px] font-bold">
                    Nama
                    <Req />
                    <TextInput value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className="mt-1" />
                    <Hint>Nama yang tercatat di log setiap aksi admin ini.</Hint>
                    <FieldError message={form.errors.name} />
                </label>
                <label className="block text-[11px] font-bold">
                    Email
                    <Req />
                    <TextInput type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className="mt-1" />
                    <Hint>Dipakai untuk masuk ke panel admin, mis. nama@pickme.id.</Hint>
                    <FieldError message={form.errors.email} />
                </label>
                {myRole === 'super_admin' && (
                    <label className="block text-[11px] font-bold">
                        Peran
                        <SelectInput
                            value={form.data.role}
                            onChange={(v) => form.setData('role', v)}
                            options={[
                                { value: 'super_admin', label: 'Super admin' },
                                { value: 'operator', label: 'Admin' },
                            ]}
                            className="mt-1"
                        />
                        <Hint>Super admin: semua akses dan mengatur akun admin lain. Admin: akses sesuai centang di bawah.</Hint>
                    </label>
                )}
                {myRole === 'super_admin' && form.data.role !== 'super_admin' && (
                    <AccessFields menus={menus} value={form.data.access} onChange={(v) => form.setData('access', v)} />
                )}
                <label className="block text-[11px] font-bold">
                    {admin ? 'Kata sandi baru' : 'Kata sandi'}
                    {admin ? <Opt /> : <Req />}
                    <TextInput
                        type="password"
                        value={form.data.password}
                        onChange={(e) => form.setData('password', e.target.value)}
                        className="mt-1"
                    />
                    <Hint>
                        {admin ? 'Kosongkan bila tidak diganti. ' : ''}Minimal 8 karakter. Berikan langsung ke pemilik akun, jangan lewat grup.
                    </Hint>
                    <FieldError message={form.errors.password} />
                </label>
            </div>
            <div className="mt-4 flex justify-end gap-2">
                <Btn variant="outline" onClick={onClose}>
                    Batal
                </Btn>
                <Btn disabled={!valid || form.processing} onClick={save}>
                    {form.processing ? 'Menyimpan...' : 'Simpan'}
                </Btn>
            </div>
        </Modal>
    );
}

/** Kelola pengguna: akun admin dan peserta. Peserta mendaftar sendiri, jadi admin hanya mengelola datanya. */
export default function Pengguna({
    tab,
    search,
    me,
    myRole,
    menus,
    admins,
    participants,
    pagination,
    filters,
    areas,
}: {
    tab: 'admin' | 'peserta';
    search: string;
    me: number;
    myRole: string;
    menus: Menu[];
    admins: Admin[];
    participants: Peserta[];
    pagination: { current: number; last: number; total: number };
    filters: Filters;
    areas: Area[];
}) {
    const page = usePage();
    const errors = page.props.errors as Record<string, string>;
    const isSuper = myRole === 'super_admin';
    const [editingAdmin, setEditingAdmin] = useState<Admin | null | 'new'>(null);
    const [q, setQ] = useState(search);
    const [confirm, confirmDialog] = useConfirm();

    // Cari, filter, urutan, dan halaman dibawa bersama (juga ke export) supaya CSV sama dengan yang terlihat.
    const params = (next: Partial<Filters> & { q?: string; page?: number } = {}) =>
        Object.fromEntries(
            Object.entries({ tab: 'peserta', q: search, ...filters, ...next }).filter((e) => e[1] !== '' && e[1] !== undefined && e[1] !== null),
        );
    const apply = (next: Partial<Filters>) => router.get(adminUrl('/pengguna'), params(next), { preserveScroll: true });

    function find(e: FormEvent) {
        e.preventDefault();
        router.get(adminUrl('/pengguna'), params({ q }), { preserveScroll: true });
    }

    const goto = (p: number) => router.get(adminUrl('/pengguna'), params({ page: p }), { preserveScroll: true });

    return (
        <AdminLayout active="pengguna" title="Peserta" subtitle="Akun admin panel dan data peserta program">
            <PillTabs
                active={tab}
                tabs={[
                    { key: 'admin', label: `Admin (${admins.filter((a) => a.active).length})`, href: adminUrl('/pengguna') },
                    { key: 'peserta', label: `Peserta (${pagination.total})`, href: adminUrl('/pengguna?tab=peserta') },
                ]}
            />
            {errors.admin && <p className="mt-4 rounded-lg bg-[#fde0dc] px-3 py-2 text-[12px] font-semibold text-[#b42318]">{errors.admin}</p>}
            {tab === 'peserta' && (
                <div className="mt-3 flex justify-end">
                    <ExportButton
                        href={adminUrl(`/pengguna/ekspor?${new URLSearchParams(params() as Record<string, string>)}`)}
                        count={pagination.total}
                        unit="peserta"
                        active={[
                            search && `cari "${search}"`,
                            filters.area && `area ${areas.find((a) => String(a.id) === filters.area)?.name ?? filters.area}`,
                            filters.status && `status ${filters.status}`,
                            filters.mahasiswa && `mahasiswa: ${filters.mahasiswa}`,
                            filters.promo && `setuju promo: ${filters.promo}`,
                            filters.perangkat === 'ganda' && 'perangkat ganda',
                            sortText(PESERTA_SORT[filters.sort], filters.dir),
                        ]}
                    />
                </div>
            )}

            {tab === 'admin' ? (
                <Card title="Akun admin" right={isSuper && <Btn onClick={() => setEditingAdmin('new')}>Tambah admin</Btn>} className="mt-4">
                    <Table head={['Nama', 'Email', 'Peran', 'Dibuat', 'Aksi']}>
                        {admins.map((a) => (
                            <tr key={a.id}>
                                <Td className="font-bold">
                                    {a.name}
                                    {a.id === me && <span className="text-ink ml-1 text-[10px] font-normal">(kamu)</span>}
                                </Td>
                                <Td>{a.email}</Td>
                                <Td>
                                    <span className="flex flex-col items-start gap-1">
                                        <b>{a.role_label}</b>
                                        {a.role !== 'super_admin' && <AccessSummary access={a.access} total={menus.length} />}
                                        {a.active ? <Chip tone="green">Aktif</Chip> : <Chip>Nonaktif</Chip>}
                                    </span>
                                </Td>
                                <Td className="text-ink">{a.created ?? '-'}</Td>
                                <Td>
                                    <span className={cn('flex gap-1.5', !isSuper && 'hidden')}>
                                        <Btn variant="outline" onClick={() => setEditingAdmin(a)}>
                                            Ubah
                                        </Btn>
                                        {a.id !== me && (
                                            <Btn
                                                variant="ghost"
                                                onClick={() =>
                                                    confirm({
                                                        title: `${a.active ? 'Nonaktifkan' : 'Aktifkan'} admin ${a.name}?`,
                                                        message: a.active
                                                            ? 'Akun ini tidak bisa membuka panel admin sampai diaktifkan lagi. Lognya tetap tersimpan.'
                                                            : 'Akun ini bisa membuka panel admin lagi.',
                                                        confirmLabel: a.active ? 'Nonaktifkan' : 'Aktifkan',
                                                        danger: a.active,
                                                        onConfirm: () =>
                                                            router.post(adminUrl(`/pengguna/admin/${a.id}/status`), {}, { preserveScroll: true }),
                                                    })
                                                }
                                            >
                                                {a.active ? 'Nonaktifkan' : 'Aktifkan'}
                                            </Btn>
                                        )}
                                    </span>
                                </Td>
                            </tr>
                        ))}
                    </Table>
                    <p className="text-ink mt-3 text-[11px]">
                        Super admin: semua akses dan mengatur akun admin. Admin: menu yang bisa dibuka dan diubah diatur per akun lewat Ubah. Akun
                        mitra dan warung diatur di Mitra dan pembayaran.
                    </p>
                </Card>
            ) : (
                <PesertaPanel
                    participants={participants}
                    total={pagination.total}
                    search={search}
                    q={q}
                    setQ={setQ}
                    find={find}
                    filters={filters}
                    areas={areas}
                    apply={apply}
                />
            )}
            {tab === 'peserta' && pagination.last > 1 && (
                <div className="mt-3 flex items-center justify-end gap-2 text-[12px]">
                    {pagination.current > 1 && (
                        <Btn variant="outline" onClick={() => goto(pagination.current - 1)}>
                            Sebelumnya
                        </Btn>
                    )}
                    <span className="text-ink">
                        Halaman {pagination.current} dari {pagination.last}
                    </span>
                    {pagination.current < pagination.last && (
                        <Btn variant="outline" onClick={() => goto(pagination.current + 1)}>
                            Berikutnya
                        </Btn>
                    )}
                </div>
            )}

            {editingAdmin && (
                <AdminDialog
                    admin={editingAdmin === 'new' ? null : editingAdmin}
                    myRole={myRole}
                    menus={menus}
                    onClose={() => setEditingAdmin(null)}
                />
            )}
            {confirmDialog}
        </AdminLayout>
    );
}
