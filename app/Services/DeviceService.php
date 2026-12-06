<?php

namespace App\Services;

use App\Models\DeviceEvent;
use App\Models\Participant;
use App\Models\ParticipantDevice;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Jejak perangkat peserta untuk mengenali satu HP yang membuat beberapa akun.
 *
 * Dua akun dianggap memakai perangkat yang sama bila:
 * - ID perangkat (disimpan di browser) sama, atau
 * - sidik jari browser sama DAN dari jaringan (IP) yang sama pada kejadian itu. Sidik jari saja bisa sama untuk HP
 *   dengan model sama, jadi tanpa IP yang sama hanya ditampilkan sebagai info "mirip", tidak menandai klaim.
 */
class DeviceService
{
    private const UNKNOWN = 'unknown-device';

    /** @param  array{lat: float, lng: float, accuracy_m: int}|null  $location  lokasi HP yang sudah divalidasi */
    public function track(Request $request, ?Participant $participant, string $eventType, ?array $location = null): string
    {
        $deviceId = $request->input('device_id') ?: $request->header('X-Device-Id') ?: self::UNKNOWN;
        $now = now();
        $device = ParticipantDevice::firstOrCreate(
            ['device_id' => $deviceId],
            ['participant_id' => $participant?->id, 'first_seen_at' => $now, 'last_seen_at' => $now],
        );

        $risk = null;
        if ($device->participant_id && $participant && $device->participant_id !== $participant->id) {
            $risk = 'account_switch';
        }

        // Pemilik pertama tetap dipertahankan: device tidak boleh dipakai sebagai akun baru.
        $device->update(['last_seen_at' => $now]);

        DeviceEvent::create([
            'participant_id' => $participant?->id,
            'device_id' => $deviceId,
            'browser_fp' => self::browserFingerprint($request),
            'event_type' => $eventType,
            'ip' => $request->ip(),
            ...($location ?? []),
            'risk_flag' => $risk,
            'reason' => $risk ? 'Device dipakai akun lain sebelumnya.' : null,
            'occurred_at' => $now,
        ]);

        return $deviceId;
    }

    public function ownerOf(string $deviceId): ?int
    {
        return ParticipantDevice::where('device_id', $deviceId)->value('participant_id');
    }

    /** Sidik jari browser dari permintaan: hanya huruf/angka heksadesimal, maksimal 64 karakter. */
    public static function browserFingerprint(Request $request): ?string
    {
        $fp = strtolower((string) $request->input('browser_fp'));

        return preg_match('/^[0-9a-f]{8,64}$/', $fp) ? $fp : null;
    }

    /**
     * Akun lain yang terhubung lewat perangkat, per peserta.
     *
     * @param  list<int>  $participantIds
     * @return array<int, array<int, array{same_device: bool, same_browser_network: bool, similar_browser: bool}>>
     */
    public function linked(array $participantIds): array
    {
        if (! $participantIds) {
            return [];
        }
        $own = DeviceEvent::whereIn('participant_id', $participantIds)->get(['participant_id', 'device_id', 'browser_fp', 'ip']);
        $devices = $own->pluck('device_id')->reject(fn ($d) => $d === self::UNKNOWN)->unique()->values();
        $fps = $own->pluck('browser_fp')->filter()->unique()->values();
        if ($devices->isEmpty() && $fps->isEmpty()) {
            return [];
        }
        $others = DeviceEvent::whereNotNull('participant_id')
            ->where(fn ($q) => $q->whereIn('device_id', $devices)->orWhereIn('browser_fp', $fps))
            ->get(['participant_id', 'device_id', 'browser_fp', 'ip']);

        $result = [];
        foreach ($own->groupBy('participant_id') as $pid => $mine) {
            $myDevices = $mine->pluck('device_id')->reject(fn ($d) => $d === self::UNKNOWN)->flip();
            $myFpIp = $mine->filter(fn ($e) => $e->browser_fp)->map(fn ($e) => $e->browser_fp.'|'.$e->ip)->flip();
            $myFps = $mine->pluck('browser_fp')->filter()->flip();
            foreach ($others as $e) {
                if ((int) $e->participant_id === (int) $pid) {
                    continue;
                }
                $link = $result[$pid][$e->participant_id] ?? ['same_device' => false, 'same_browser_network' => false, 'similar_browser' => false];
                $link['same_device'] = $link['same_device'] || $myDevices->has($e->device_id);
                $link['same_browser_network'] = $link['same_browser_network'] || ($e->browser_fp && $myFpIp->has($e->browser_fp.'|'.$e->ip));
                $link['similar_browser'] = $link['similar_browser'] || ($e->browser_fp && $myFps->has($e->browser_fp));
                if (in_array(true, $link, true)) {
                    $result[$pid][$e->participant_id] = $link;
                }
            }
        }

        return $result;
    }

    /** Apakah peserta memakai perangkat yang sama dengan akun lain (dasar tanda klaim dan lencana admin). */
    public function sharesDevice(Participant $participant): bool
    {
        return collect($this->linked([$participant->id])[$participant->id] ?? [])
            ->contains(fn ($link) => $link['same_device'] || $link['same_browser_network']);
    }

    /** Subquery id peserta yang memakai perangkat sama dengan akun lain (aturan sama dengan sharesDevice). */
    public static function sharedParticipantIds(): Builder
    {
        // Kolom kesamaan ada di ON supaya index (device_id, browser_fp) dipakai, bukan memasangkan semua baris.
        $sameDevice = DB::table('device_events as a')
            ->join('device_events as b', fn ($j) => $j->on('a.device_id', '=', 'b.device_id')->on('a.participant_id', '!=', 'b.participant_id'))
            ->whereNotNull('a.participant_id')->whereNotNull('b.participant_id')->where('a.device_id', '!=', self::UNKNOWN)
            ->select('a.participant_id');
        $sameBrowserNetwork = DB::table('device_events as a')
            ->join('device_events as b', fn ($j) => $j->on('a.browser_fp', '=', 'b.browser_fp')->on('a.ip', '=', 'b.ip')->on('a.participant_id', '!=', 'b.participant_id'))
            ->whereNotNull('a.participant_id')->whereNotNull('b.participant_id')->whereNotNull('a.browser_fp')
            ->select('a.participant_id');

        return $sameDevice->union($sameBrowserNetwork);
    }
}
