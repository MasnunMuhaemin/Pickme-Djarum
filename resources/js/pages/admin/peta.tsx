import { ExportButton, SelectInput } from '@/features/admin/ui';
import AdminLayout from '@/layouts/admin-layout';
import { adminUrl } from '@/lib/paths';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import type { Map as LeafletMap } from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Minus, Plus } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

type Outlet = {
    id: number;
    code: string;
    label: string;
    name: string;
    area_id: number | null;
    area_ids: number[];
    area: string | null;
    active: boolean;
    used: number;
    total: number;
    lat: number | null;
    lng: number | null;
};
type Partner = { id: number; name: string; lat: number | null; lng: number | null; maps: string | null };
type Area = { id: number; name: string; outlets: number; participants: number; lat: number | null; lng: number | null; radius: number | null };
type Campus = { name: string; short: string; lat: number; lng: number };

const PIN = 'grid place-items-center border-2 border-white font-extrabold shadow-[0_2px_6px_rgba(0,0,0,0.3)]';

function distanceMeters(aLat: number, aLng: number, bLat: number, bLng: number): number {
    const rad = (d: number) => (d * Math.PI) / 180;
    const dLat = rad(bLat - aLat);
    const dLng = rad(bLng - aLng);
    const h = Math.sin(dLat / 2) ** 2 + Math.cos(rad(aLat)) * Math.cos(rad(bLat)) * Math.sin(dLng / 2) ** 2;
    return 6371000 * 2 * Math.atan2(Math.sqrt(h), Math.sqrt(1 - h));
}

function distanceLabel(meters: number): string {
    return meters < 1000 ? `${Math.round(meters)} m` : `${(meters / 1000).toFixed(1).replace('.', ',')} km`;
}

function Card({ eyebrow, children, className }: { eyebrow: string; children: React.ReactNode; className?: string }) {
    return (
        <section className={cn('rounded-3xl bg-white p-5', className)}>
            <p className="text-ink text-[11px] font-extrabold tracking-widest uppercase">{eyebrow}</p>
            <div className="mt-2">{children}</div>
        </section>
    );
}

/** CMS Peta (desain): tab Titik dan mitra, dan tab Sebaran peserta (lingkaran per area kos dengan jumlah pesertanya). */
export default function Peta({
    outlets,
    partners,
    areas,
    campus,
    withoutArea,
    participantsByOutlet,
}: {
    outlets: Outlet[];
    partners: Partner[];
    areas: Area[];
    campus: Campus;
    withoutArea: number;
    participantsByOutlet: Record<string, number>;
}) {
    const [tab, setTab] = useState<'titik' | 'sebaran'>('titik');
    // Filter: semua, hanya warung, hanya mitra, atau satu area (warung area itu dan peserta area itu).
    const [filter, setFilter] = useState<string>('semua');
    const [pickedId, setPickedId] = useState<number | null>(outlets.find((o) => o.lat !== null)?.id ?? outlets[0]?.id ?? null);
    const picked = outlets.find((o) => o.id === pickedId) ?? null;
    const el = useRef<HTMLDivElement>(null);
    const map = useRef<LeafletMap | null>(null);
    const fitted = useRef(false);

    const areaId = filter.startsWith('area-') ? Number(filter.slice(5)) : null;
    const shownOutlets = useMemo(
        // Tab Sebaran hanya lingkaran area, supaya label jumlah peserta tidak tertutup pin warung.
        () =>
            tab === 'sebaran'
                ? []
                : outlets.filter((o) => o.lat !== null && !['mitra', 'kos'].includes(filter) && (areaId === null || o.area_id === areaId)),
        [outlets, tab, filter, areaId],
    );
    const shownPartners = useMemo(
        () => (tab === 'titik' && (filter === 'semua' || filter === 'mitra') ? partners.filter((p) => p.lat !== null) : []),
        [partners, tab, filter],
    );
    // Pin area kos: lapisan sendiri (terpisah dari warung dan mitra), juga tampil saat satu area dipilih.
    const shownAreas = useMemo(
        () => (tab === 'titik' ? areas.filter((a) => a.lat !== null && (filter === 'semua' || filter === 'kos' || a.id === areaId)) : []),
        [areas, tab, filter, areaId],
    );

    // Lingkaran area kos di tab Sebaran: butuh titik tengah; radius dari master area.
    const circleAreas = useMemo(
        () => (tab === 'sebaran' ? areas.filter((a) => a.lat !== null && a.lng !== null && (areaId === null || a.id === areaId)) : []),
        [areas, tab, areaId],
    );
    const participantTotal = areas.reduce((n, a) => n + a.participants, 0) + withoutArea;
    const areasByCount = useMemo(() => [...areas].sort((a, b) => b.participants - a.participants), [areas]);
    const outletParticipants = picked ? (participantsByOutlet[picked.id] ?? 0) : 0;
    const pickedAreas = useMemo(() => (picked ? areas.filter((a) => picked.area_ids.includes(a.id)) : []), [areas, picked]);
    // shortcut: mitra "umum" tidak punya area/outlet_id, jadi dipilih menurut jarak terdekat. Ganti bila ada relasi eksplisit.
    const nearbyPartners = useMemo(() => {
        if (!picked || picked.lat === null || picked.lng === null) return [];
        return partners
            .filter((p) => p.lat !== null && p.lng !== null)
            .map((p) => ({ ...p, distance: distanceMeters(picked.lat!, picked.lng!, p.lat!, p.lng!) }))
            .sort((a, b) => a.distance - b.distance)
            .slice(0, 5);
    }, [partners, picked]);

    useEffect(() => {
        let layer: { remove: () => void } | null = null;
        let stopLabels: (() => void) | null = null;
        let cancelled = false;
        import('leaflet').then((L) => {
            if (cancelled || !el.current) return;
            if (!map.current) {
                map.current = L.map(el.current, { zoomControl: false }).setView([campus.lat, campus.lng], 14);
                L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { maxZoom: 19, attribution: '&copy; OpenStreetMap' }).addTo(
                    map.current,
                );
            }
            const icon = (html: string, size: number) => L.divIcon({ html, className: '', iconSize: [size, size], iconAnchor: [size / 2, size / 2] });
            // Pin tetes: tidak ada bentuk lingkaran pada titik, mitra, maupun peserta.
            const pinIcon = (text: string, tone: string, size: number) =>
                L.divIcon({
                    html: `<span class="grid place-items-center border-2 border-white font-extrabold shadow-[0_2px_6px_rgba(0,0,0,0.3)] ${tone}" style="width:${size}px;height:${size}px;border-radius:50% 50% 50% 0;transform:rotate(-45deg)"><span class="rotate-45">${text}</span></span>`,
                    className: '',
                    iconSize: [size, size + 8],
                    iconAnchor: [size / 2, size + 8],
                });
            const group = L.featureGroup();
            circleAreas.forEach((a) => {
                if (a.radius) {
                    L.circle([a.lat!, a.lng!], { radius: a.radius, color: '#4d6b17', weight: 2, fillColor: '#8fc31f', fillOpacity: 0.25 }).addTo(
                        group,
                    );
                }
            });
            // Label area: yang berdekatan di layar digabung jadi satu label bertingkat supaya tidak bertumpuk; dihitung ulang tiap zoom.
            const labels = L.featureGroup().addTo(group);
            const drawLabels = () => {
                labels.clearLayers();
                const clusters: { at: [number, number]; x: number; y: number; lines: string[] }[] = [];
                circleAreas.forEach((a) => {
                    const pt = map.current!.latLngToLayerPoint([a.lat!, a.lng!]);
                    const line = `${a.name} · ${a.participants} peserta`;
                    const near = clusters.find((c) => Math.abs(c.x - pt.x) < 150 && Math.abs(c.y - pt.y) < 24 + c.lines.length * 18);
                    if (near) near.lines.push(line);
                    else clusters.push({ at: [a.lat!, a.lng!], x: pt.x, y: pt.y, lines: [line] });
                });
                clusters.forEach((c) =>
                    L.marker(c.at, {
                        icon: L.divIcon({
                            html: `<span class="inline-block -translate-x-1/2 -translate-y-1/2 whitespace-nowrap rounded-2xl border-2 border-[#4d6b17] bg-white px-2.5 py-1 text-[11px] leading-[1.5] font-extrabold text-[#0b0b0b] shadow">${c.lines.join('<br>')}</span>`,
                            className: '',
                            iconSize: [0, 0],
                            iconAnchor: [0, 0],
                        }),
                        title: c.lines.join(', '),
                        zIndexOffset: 500,
                    }).addTo(labels),
                );
            };
            drawLabels();
            map.current.on('zoomend', drawLabels);
            stopLabels = () => map.current?.off('zoomend', drawLabels);
            L.marker([campus.lat, campus.lng], {
                icon: icon(`<span class="${PIN} size-10 rounded-full bg-[#f2b134] text-[13px] text-black">${campus.short}</span>`, 40),
            })
                .bindTooltip(campus.name, { permanent: tab === 'titik', direction: 'bottom', offset: [0, 18], className: 'peta-label' })
                .addTo(group);
            shownOutlets.forEach((o) => {
                const selected = o.id === pickedId;
                L.marker([o.lat!, o.lng!], {
                    icon: pinIcon(
                        o.label,
                        selected ? 'bg-[#0b0b0b] text-[#8fc31f] text-[13px]' : 'bg-[#8fc31f] text-black text-[12px]',
                        selected ? 44 : 36,
                    ),
                    title: `${o.code} · ${o.name}`,
                    zIndexOffset: selected ? 1000 : 0,
                })
                    .bindTooltip(`<b>${o.code} · ${o.name}</b><br>${o.area ?? '-'} · ${o.used}/${o.total} kotak terpakai`, {
                        direction: 'top',
                        offset: [0, -16],
                    })
                    .on('click', () => setPickedId(o.id))
                    .addTo(group);
            });
            shownAreas.forEach((a) => {
                // Tanpa lingkaran: hanya label nama area di titiknya.
                L.marker([a.lat!, a.lng!], {
                    icon: L.divIcon({
                        html: `<span class="inline-block -translate-x-1/2 -translate-y-1/2 whitespace-nowrap rounded-full border-2 border-[#7a5410] bg-[#fff6dc] px-2.5 py-1 text-[11px] font-extrabold text-[#7a5410] shadow">${a.name}</span>`,
                        className: '',
                        iconSize: [0, 0],
                        iconAnchor: [0, 0],
                    }),
                    title: `Area kos ${a.name}`,
                    zIndexOffset: -500,
                }).addTo(group);
            });
            shownPartners.forEach((p) => {
                L.marker([p.lat!, p.lng!], {
                    icon: pinIcon('M', 'bg-[#0b0b0b] text-[#8fc31f] text-[12px]', 32),
                    title: p.name,
                })
                    .bindTooltip(p.name, { direction: 'top', offset: [0, -14] })
                    .addTo(group);
            });
            group.addTo(map.current);
            layer = group;
            // Tampilan awal: pas ke semua titik (sekali saja, supaya zoom admin tidak direset saat ganti filter).
            if (!fitted.current && group.getLayers().length > 1) {
                map.current.fitBounds(group.getBounds(), { padding: [50, 50], maxZoom: 16 });
                fitted.current = true;
            }
        });
        return () => {
            cancelled = true;
            stopLabels?.();
            layer?.remove();
        };
    }, [tab, filter, pickedId, campus, shownOutlets, shownPartners, shownAreas, circleAreas]);

    useEffect(() => () => void map.current?.remove(), []);

    const chips = [
        { key: 'semua', label: 'Semua' },
        ...(tab === 'titik'
            ? [
                  { key: 'warung', label: `Warung ${outlets.length}` },
                  { key: 'kos', label: `Area kos ${areas.filter((a) => a.lat !== null).length}` },
                  { key: 'mitra', label: `Mitra ${partners.filter((p) => p.lat !== null).length}` },
              ]
            : []),
        ...areas
            .filter((a) => (tab === 'sebaran' ? a.participants > 0 : a.outlets > 0))
            .map((a) => ({ key: `area-${a.id}`, label: `${a.name} ${tab === 'sebaran' ? a.participants : a.outlets}` })),
    ];
    const mapsLink = picked?.lat != null ? `https://www.google.com/maps/search/?api=1&query=${picked.lat},${picked.lng}` : null;

    return (
        <AdminLayout
            active="peta"
            title="Peta"
            subtitle={
                tab === 'titik' ? `Sebaran ${outlets.length} warung dan mitra program.` : 'Sebaran peserta menurut area kos yang dipilih saat daftar.'
            }
        >
            <div className="-mt-2 mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex rounded-full border border-[#ece6cc] bg-white p-1">
                    {(
                        [
                            ['titik', 'Titik dan mitra'],
                            ['sebaran', 'Sebaran peserta'],
                        ] as const
                    ).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => {
                                setTab(key);
                                if (key === 'sebaran' && (filter === 'warung' || filter === 'mitra')) setFilter('semua');
                            }}
                            className={cn('rounded-full px-5 py-2 text-[13px] font-extrabold', tab === key ? 'bg-[#0b0b0b] text-white' : 'text-ink')}
                        >
                            {label}
                        </button>
                    ))}
                </div>
                <div className="flex flex-wrap gap-2">
                    {tab === 'titik' ? (
                        <>
                            <Link
                                href={adminUrl('/master-data/warung')}
                                className="bg-lime flex h-10 items-center rounded-full px-5 text-[13px] font-extrabold"
                            >
                                Atur koordinat
                            </Link>
                            {mapsLink && (
                                <a
                                    href={mapsLink}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="flex h-10 items-center rounded-full border-2 border-[#0b0b0b] px-5 text-[13px] font-extrabold"
                                >
                                    Buka di Google Maps
                                </a>
                            )}
                        </>
                    ) : (
                        <ExportButton
                            href={adminUrl('/peta/ekspor')}
                            label="Export CSV agregat"
                            note="Jumlah peserta per area dan per warung (bukan data per peserta). Tidak mengikuti filter peta."
                        />
                    )}
                </div>
            </div>

            <div className="mb-4 flex flex-wrap gap-2">
                {chips.map((c) => (
                    <button
                        key={c.key}
                        type="button"
                        onClick={() => setFilter(c.key)}
                        className={cn(
                            'rounded-full border px-4 py-2 text-[13px] font-extrabold',
                            filter === c.key ? 'border-[#0b0b0b] bg-[#0b0b0b] text-white' : 'border-[#ece6cc] bg-white',
                        )}
                    >
                        {c.label}
                    </button>
                ))}
            </div>

            <div className="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_340px]">
                <div className="relative isolate min-h-[560px] overflow-hidden rounded-3xl border border-[#ece6cc] xl:min-h-[680px]">
                    <div ref={el} className="absolute inset-0 z-0" aria-label="Peta warung, mitra, dan sebaran peserta" />
                    {tab === 'sebaran' && (
                        <span className="absolute top-4 left-4 z-[1000] rounded-full bg-white px-4 py-2 text-[12px] font-bold shadow">
                            Lingkaran per area kos dan jumlah pesertanya; tanpa nama dan nomor
                        </span>
                    )}
                    <div className="absolute top-4 right-4 z-[1000] flex flex-col overflow-hidden rounded-2xl bg-white shadow">
                        <button type="button" onClick={() => map.current?.zoomIn()} aria-label="Perbesar" className="grid size-11 place-items-center">
                            <Plus className="size-5" strokeWidth={2.5} />
                        </button>
                        <span className="mx-2 border-t border-[#e3dcb0]" />
                        <button
                            type="button"
                            onClick={() => map.current?.zoomOut()}
                            aria-label="Perkecil"
                            className="grid size-11 place-items-center"
                        >
                            <Minus className="size-5" strokeWidth={2.5} />
                        </button>
                    </div>
                    <p className="absolute bottom-4 left-4 z-[1000] flex gap-4 rounded-2xl bg-white px-4 py-2.5 text-[13px] font-bold shadow">
                        {tab === 'titik' && (
                            <span className="flex items-center gap-1.5">
                                <span className="bg-lime size-3 rounded-sm" /> Warung
                            </span>
                        )}
                        {tab === 'sebaran' && (
                            <span className="flex items-center gap-1.5">
                                <span className="size-3 rounded-full border-2 border-[#4d6b17] bg-[#8fc31f]/40" /> Area kos
                            </span>
                        )}
                        {tab === 'titik' && (
                            <>
                                <span className="flex items-center gap-1.5">
                                    <span className="size-3 rounded-sm border-2 border-[#7a5410] bg-[#fff6dc]" /> Area kos
                                </span>
                                <span className="flex items-center gap-1.5">
                                    <span className="size-3 rounded-sm bg-[#0b0b0b]" /> Mitra
                                </span>
                            </>
                        )}
                        <span className="flex items-center gap-1.5">
                            <span className="size-3 rounded-full bg-[#f2b134]" /> Kampus
                        </span>
                    </p>
                </div>

                <div className="space-y-4">
                    {tab === 'titik' ? (
                        <>
                            <Card eyebrow="Warung terpilih">
                                {picked ? (
                                    <>
                                        <span className="bg-lime inline-block rounded-full px-3 py-1 text-[12px] font-extrabold">{picked.code}</span>
                                        <h2 className="mt-2 text-[22px] leading-tight font-extrabold text-[#0b0b0b]">{picked.name}</h2>
                                        <p className="text-ink text-[13px]">{picked.area ?? '-'}</p>
                                        <div className="mt-4 flex justify-between text-[13px]">
                                            <span className="text-ink">Kotak terpakai</span>
                                            <span className="font-extrabold">
                                                {picked.used}/{picked.total}
                                            </span>
                                        </div>
                                        <span className="mt-1.5 block h-2 overflow-hidden rounded-full bg-[#f1ecd4]">
                                            <span
                                                className="bg-lime block h-full rounded-full"
                                                style={{ width: `${picked.total ? (picked.used / picked.total) * 100 : 0}%` }}
                                            />
                                        </span>
                                        <span
                                            className={cn(
                                                'mt-3 inline-block rounded-full px-3 py-1 text-[12px] font-extrabold',
                                                picked.active ? 'bg-lime-soft' : 'bg-[#fde0dc] text-[#b42318]',
                                            )}
                                        >
                                            {picked.active ? 'Aktif' : 'Dijeda'}
                                        </span>
                                        {picked.lat === null && <p className="mt-2 text-[12px] text-[#b07a12]">Titik peta warung ini belum diisi.</p>}
                                        <div className="mt-4 grid grid-cols-2 gap-2">
                                            <Link
                                                href={adminUrl('/master-data/warung')}
                                                className="bg-lime flex h-10 items-center justify-center rounded-full text-[13px] font-extrabold"
                                            >
                                                Detail warung
                                            </Link>
                                            <Link
                                                href={adminUrl(`/papan/${picked.code}`)}
                                                className="flex h-10 items-center justify-center rounded-full border-2 border-[#0b0b0b] text-[13px] font-extrabold"
                                            >
                                                Lihat board
                                            </Link>
                                        </div>
                                    </>
                                ) : (
                                    <p className="text-ink text-[13px]">Belum ada warung.</p>
                                )}
                            </Card>
                            <Card eyebrow="Area">
                                <ul className="space-y-2.5 text-[14px]">
                                    {pickedAreas.map((a) => (
                                        <li key={a.id} className="flex items-center justify-between">
                                            <span className="flex items-center gap-2 font-bold">
                                                <span className="bg-lime size-2.5 rounded-full" /> {a.name}
                                            </span>
                                            <span className="font-extrabold tabular-nums">{a.outlets}</span>
                                        </li>
                                    ))}
                                    {pickedAreas.length === 0 && <li className="text-ink">Warung ini belum punya area kos.</li>}
                                </ul>
                            </Card>
                            <Card eyebrow="Mitra di peta">
                                <ul className="space-y-2.5 text-[14px]">
                                    {nearbyPartners.map((p) => (
                                        <li key={p.id} className="flex items-center gap-2.5 font-bold">
                                            <span className="text-lime grid size-6 place-items-center rounded-md bg-[#0b0b0b] text-[11px] font-extrabold">
                                                M
                                            </span>
                                            <span className="flex-1">{p.name}</span>
                                            <span className="text-ink text-[11px] font-semibold">{distanceLabel(p.distance)}</span>
                                        </li>
                                    ))}
                                    {nearbyPartners.length === 0 && <li className="text-ink">Belum ada mitra dekat warung ini.</li>}
                                </ul>
                                <Link
                                    href={adminUrl('/master-data/mitra')}
                                    className="mt-4 flex h-10 items-center justify-center rounded-full border-2 border-[#0b0b0b] text-[13px] font-extrabold"
                                >
                                    Kelola mitra
                                </Link>
                            </Card>
                        </>
                    ) : (
                        <>
                            <Card eyebrow="Sebaran peserta">
                                <p className="text-[40px] leading-none font-extrabold text-[#0b0b0b]">{participantTotal}</p>
                                <p className="text-ink mt-1 mb-4 text-[13px]">peserta, menurut area kos saat daftar</p>
                                <ul className="space-y-2 text-[13px]">
                                    {areasByCount.map((a) => (
                                        <li key={a.id} className="flex items-center justify-between gap-3">
                                            <button
                                                type="button"
                                                onClick={() => setFilter(`area-${a.id}`)}
                                                className="text-left font-bold hover:underline"
                                            >
                                                {a.name}
                                                {a.lat === null ? <span className="ml-1 font-normal text-[#b07a12]">· titik belum diisi</span> : null}
                                                {a.lat !== null && !a.radius ? (
                                                    <span className="ml-1 font-normal text-[#b07a12]">· radius belum diisi</span>
                                                ) : null}
                                            </button>
                                            <span className="font-extrabold tabular-nums">{a.participants}</span>
                                        </li>
                                    ))}
                                    {withoutArea > 0 && (
                                        <li className="flex items-center justify-between gap-3">
                                            <span className="font-bold">Tanpa area</span>
                                            <span className="font-extrabold tabular-nums">{withoutArea}</span>
                                        </li>
                                    )}
                                </ul>
                                <Link
                                    href={adminUrl('/master-data/area')}
                                    className="mt-4 flex h-10 items-center justify-center rounded-full border-2 border-[#0b0b0b] text-[13px] font-extrabold"
                                >
                                    Atur titik dan radius area
                                </Link>
                            </Card>
                            <Card eyebrow="Per warung">
                                {picked ? (
                                    <>
                                        <span className="bg-lime inline-block rounded-full px-3 py-1 text-[12px] font-extrabold">{picked.code}</span>
                                        <h2 className="mt-2 text-[22px] leading-tight font-extrabold text-[#0b0b0b]">{picked.name}</h2>
                                        <p className="text-ink text-[13px]">
                                            {picked.area ?? '-'} · {outletParticipants} peserta klaim berhasil di warung ini
                                        </p>
                                    </>
                                ) : (
                                    <p className="text-ink text-[13px]">Belum ada warung.</p>
                                )}
                                <SelectInput
                                    value={pickedId ? String(pickedId) : ''}
                                    onChange={(v) => setPickedId(Number(v))}
                                    placeholder="Ganti warung"
                                    options={outlets.map((o) => ({ value: String(o.id), label: `Ganti warung: ${o.code} · ${o.name}` }))}
                                    className="mt-4"
                                />
                            </Card>
                            <Card eyebrow="Cara membaca">
                                <p className="text-ink text-[13px] leading-relaxed">
                                    Setiap lingkaran adalah satu area kos: titik tengah dan besarnya (radius) diisi admin di Master data &gt; Area.
                                    Angkanya jumlah peserta yang memilih area itu saat daftar. Lokasi HP peserta tidak dibaca.
                                </p>
                            </Card>
                        </>
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
