<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Claim;
use App\Models\Gift;
use App\Models\Partner;
use App\Models\User;
use App\Models\Voucher;
use App\Services\RewardCreationService;
use App\Support\ActivityLogger;
use App\Support\AdminQueues;
use App\Support\ExportGuard;
use App\Support\Mask;
use App\Support\Waktu;
use App\Support\WaTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A3 Antrean pemenuhan. Tab: Top up (pulsa/kuota diisi admin), Token listrik (Berhasil wajib nomor referensi agregator, Gagal wajib alasan
 * dan menambah hitungan), Bensin tunai (Hubungi lewat WhatsApp lalu Serahkan dengan tanggal dan penerima),
 * Merch dan LE (Kirim lalu Selesai, dengan tanggal). Permintaan yang 3 kali salah tampil di "Perlu bantuan admin".
 */
class FulfillmentController extends Controller
{
    private const TABS = ['topup', 'token', 'bensin', 'barang', 'bantuan'];

    public function index(Request $request): Response
    {
        $max = (int) config('participant.destination_max_failures');
        $lihat = $request->query('lihat');
        $view = $lihat === 'riwayat' ? 'riwayat' : 'antrean';
        $with = ['claim.participant', 'claim.outlet', 'voucherType', 'mysteryPrize'];

        // Gunakan allTopups() dari AdminQueues yang filter berdasarkan voucherType fulfillment='kuota'
        $topups = AdminQueues::topups()->with($with)->oldest('updated_at')->get();
        $tokens = Voucher::with($with)->where('type', 'token')
            ->whereIn('status', ['pending_process', 'pending_data', 'rejected', 'sent'])
            ->orderByRaw("status = 'pending_process' desc")->oldest()->get();
        $fuel = Voucher::with($with)->where('type', 'bensin')
            ->whereIn('status', ['pending', 'contacted', 'handed_over'])
            ->orderByRaw("status = 'handed_over' asc")->oldest()->get();
        $goods = Gift::with('claim.participant', 'claim.outlet')->whereIn('type', AdminQueues::GIFT_TYPES)
            ->whereIn('status', ['pending_address', 'ready_to_ship', 'shipping', 'done'])
            ->orderByRaw("status = 'done' asc")->oldest()->get();
        $help = AdminQueues::needsHelp()->with($with)->oldest()->get();

        // counts: untuk antrean view, hitung dari AdminQueues topups (hanya pending_process)
        $counts = [
            'topup' => AdminQueues::topups()->count(),
            'token' => AdminQueues::tokens()->count(),
            'bensin' => AdminQueues::fuel()->count(),
            'barang' => AdminQueues::goods()->count(),
            'bantuan' => $help->count(),
        ];

        // historyCounts: untuk riwayat view, hitung total voucher kuota (dari allTopups)
        $historyCounts = [
            'topup' => AdminQueues::allTopups()->count(),
            'token' => Voucher::where('type', 'token')->count(),
            'bensin' => Voucher::where('type', 'bensin')->count(),
            'barang' => AdminQueues::goods()->count(),
            'bantuan' => AdminQueues::needsHelp()->count(),
        ];

        $rows = $this->rows($request, $view, $max);

        // Tanpa pilihan tab: buka tab pertama yang ada antreannya.
        $tab = in_array($request->query('tab'), self::TABS, true)
            ? $request->query('tab')
            : (collect(self::TABS)->first(fn ($t) => $counts[$t] > 0) ?? 'topup');

        return Inertia::render('admin/pemenuhan', [
            'tab' => $tab, 'counts' => $counts, 'rows' => $rows,
            'from' => $request->query('dari'), 'to' => $request->query('sampai'),
            'view' => $view, 'historyCounts' => $historyCounts,
        ]);
    }

    /** Baris tiap tab untuk tampilan antrean/riwayat; dipakai halaman dan export supaya CSV sama dengan layar. */
    private function rows(Request $request, string $view, int $max): array
    {
        $with = ['claim.participant', 'claim.outlet', 'voucherType', 'mysteryPrize'];
        // Filter tanggal di layar (dari/sampai) berdasarkan waktu terakhir diperbarui.
        $day = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
        $from = $day($request->query('dari'));
        $to = $day($request->query('sampai'));
        $date = fn ($q) => $q->when($from, fn ($q) => $q->where('updated_at', '>=', Waktu::dayStart($from)))
            ->when($to, fn ($q) => $q->where('updated_at', '<=', Waktu::dayEnd($to)));

        // Selalu ambil semua data voucher untuk rows
        // Query langsung semua voucher type 'voucher' untuk topup section
        $topupsAll = Voucher::with($with)->where('type', 'voucher')->tap($date)->get();
        $tokensAll = Voucher::with($with)->where('type', 'token')->tap($date)->get();
        $fuelAll = Voucher::with($with)->where('type', 'bensin')->tap($date)->get();
        $goodsAll = Gift::with('claim.participant', 'claim.outlet')->whereIn('type', AdminQueues::GIFT_TYPES)->tap($date)->get();
        // Untuk bantuan: ambil vouchers dengan status needs_admin atau pending_process (sudah melalui help)
        $helpAll = Voucher::with($with)->whereIn('status', ['needs_admin', 'pending_process'])->tap($date)->get();

        $topupRows = $topupsAll->map(fn (Voucher $v) => $this->voucherRow($v, 'topup', $max, $request));
        $tokenRows = $tokensAll->map(fn (Voucher $v) => $this->voucherRow($v, 'token', $max, $request));
        $fuelRows = $fuelAll->map(fn (Voucher $v) => $this->voucherRow($v, 'bensin', 0, $request));
        $goodsRows = $goodsAll->map(fn (Gift $g) => $this->giftRow($g, $request));
        $helpRows = $helpAll->map(fn (Voucher $v) => $this->voucherRow($v, 'bantuan', 0, $request));

        if ($view === 'antrean') {
            // Filter antrean: hanya tampilkan yang belum selesai dan bukan rejected
            $topupRows = $topupRows->filter(fn ($r) => ! $r['done'] && $r['status'] !== 'handed_over' && $r['status'] !== 'sent' && $r['status'] !== 'rejected');
            $tokenRows = $tokenRows->filter(fn ($r) => ! $r['done'] && $r['status'] !== 'handed_over' && $r['status'] !== 'sent' && $r['status'] !== 'rejected');
            $fuelRows = $fuelRows->filter(fn ($r) => $r['status'] !== 'handed_over' && ! $r['done'] && $r['status'] !== 'sent' && $r['status'] !== 'rejected');
            $goodsRows = $goodsRows->filter(fn ($r) => ! $r['done']);
            $helpRows = $helpRows->filter(fn ($r) => ! $r['done']);
        }
        // Jika view riwayat, tampilkan semua tanpa filter (sudah di atas)

        $rows = [
            'topup' => $topupRows->values()->all(),
            'token' => $tokenRows->values()->all(),
            'bensin' => $fuelRows->values()->all(),
            'barang' => $goodsRows->values()->all(),
            'bantuan' => $helpRows->values()->all(),
        ];

        return $rows;
    }

    /** Satu baris antrean voucher (top up, token, bensin, perlu bantuan) dalam bentuk yang sama untuk daftar dan detail. */
    private function voucherRow(Voucher $v, string $kind, int $max, Request $req): array
    {
        $participant = $v->claim?->participant;
        [$label, $done] = match ($v->status) {
            'pending_process' => [$kind === 'token' ? 'Siap diproses' : 'Siap di-top up', false],
            'pending_data' => ['Menunggu nomor', false],
            'rejected' => ['Menunggu isi ulang', false],
            'needs_admin' => ['Perlu bantuan', false],
            'pending' => ['Menunggu dihubungi', false],
            'contacted' => ['Dihubungi', false],
            'handed_over' => ['Diserahkan', true],
            'sent' => ['Token terkirim', true],
            'done' => ['Sudah di-top up', true],
            default => [$v->status, true],
        };
        $prize = match (true) {
            (bool) $v->mysteryPrize => "Mystery gift: {$v->mysteryPrize->name}",
            $v->type === 'token' => 'Token listrik',
            $v->type === 'bensin' => 'Bensin tunai',
            default => $v->voucherType?->name ?? 'Pulsa/kuota',
        };
        // Teks pesan diatur admin di Pengaturan > Pesan WhatsApp.
        $message = WaTemplates::render(match ($kind) {
            'bensin' => 'fuel',
            'bantuan' => 'help',
            default => 'prize_general',
        }, ['nama' => $participant?->name]);

        return [
            'key' => "v{$v->id}",
            'id' => $v->id,
            'kind' => $kind,
            'type' => $v->type,
            'name' => $participant?->name ?? '-',
            'whatsapp' => Mask::forAdmin($participant?->whatsapp),
            'prize' => $prize,
            'value' => $this->rupiah($v->amount()),
            'status' => $v->status,
            'label' => $label,
            'done' => $done,
            'at' => Waktu::wib($v->updated_at, 'd/m H:i'),
            'claim' => $v->claim?->claim_code,
            'claim_id' => $v->claim_id,
            'participant_id' => $v->claim?->participant_id,
            'outlet' => $v->claim?->outlet ? "{$v->claim->outlet->code} · {$v->claim->outlet->name}" : null,
            'destination' => Mask::forAdmin($v->destination),
            'failed' => $v->failed_attempts,
            'max' => $max,
            'fail_reason' => $v->fail_reason,
            'handed' => $v->status === 'handed_over' ? trim((Waktu::wib($v->processed_at, 'd M Y') ?? '').' · '.($v->reference ?? '')) : null,
            'wa' => Mask::waLink($participant?->whatsapp, $message),
            'processed' => $this->computeProcessed($v, $req),
        ];
    }

    /** @var array<string, array{by: string, at: ?string}>|null log proses terakhir per "jenis:id", dimuat sekali per permintaan */
    private ?array $processorLogs = null;

    /** Admin atau mitra kuota yang terakhir memproses item ini, dari log aktivitas. */
    private function processorLog(string $type, int $id): ?array
    {
        if ($this->processorLogs === null) {
            $actions = ['voucher.topup_done', 'mystery.topup_done', 'voucher.topup_wrong_number', 'token.sent', 'token.failed',
                'fuel.contacted', 'fuel.handed_over', 'voucher.help_resolved', 'gift.shipped', 'gift.completed'];
            $logs = ActivityLog::whereIn('action', $actions)->whereIn('actor_type', ['admin', 'partner'])->orderBy('id')->get();
            $admins = User::whereIn('id', $logs->where('actor_type', 'admin')->pluck('actor_id'))->pluck('name', 'id');
            $partners = Partner::whereIn('id', $logs->where('actor_type', 'partner')->pluck('actor_id'))->pluck('name', 'id');
            $this->processorLogs = [];
            foreach ($logs as $log) {
                $this->processorLogs["{$log->subject_type}:{$log->subject_id}"] = [
                    'by' => $log->actor_type === 'partner' ? 'Mitra '.($partners[$log->actor_id] ?? '') : ($admins[$log->actor_id] ?? 'Admin'),
                    'at' => Waktu::wib($log->created_at),
                ];
            }
        }

        return $this->processorLogs["{$type}:{$id}"] ?? null;
    }

    private function computeProcessed(Voucher $v, Request $req, ?string $action = null): ?array
    {
        $status = $v->status;
        $log = $this->processorLog('voucher', $v->id);

        // Gunakan action yang diberikan sebagai parameter, atau turunkan dari status
        // Jika action tidak diberikan, turunkan dari status, namun pending_process perlu pengecekan khusus
        $computedAction = $action ?? match ($status) {
            'handed_over' => 'Mencatat serah terima',
            'sent' => 'Menandai token berhasil',
            'done' => 'Menandai sudah di-top up',
            'needs_admin' => 'Memperbaiki nomor tujuan',
            'rejected' => 'Menandai nomor tidak bisa diisi',
            'pending_process' => null, // Akan dicek apakah memiliki indikator resolusi
            default => null,
        };

        // Jika action masih null dan status pending_process, cek indikator bahwa voucher
        // baru saja diselesaikan dari needs_admin (fail_reason null setelah helpResolve)
        if (! $computedAction && $status === 'pending_process' && $v->fail_reason === null) {
            $computedAction = 'Memperbaiki nomor tujuan';
        }

        // Jika masih null, gunakan action default berdasarkan status
        if (! $computedAction) {
            $computedAction = match ($status) {
                'pending_process' => 'Siap diproses',
                default => 'Unknown',
            };
        }

        return [
            'by' => $log['by'] ?? '-',
            'at' => $log['at'] ?? null,
            'action' => $computedAction,
            'reference' => $v->reference ?? null,
        ];
    }

    private function giftRow(Gift $g, Request $req): array
    {
        $participant = $g->claim?->participant;
        $labels = ['pending_address' => 'Menunggu alamat', 'ready_to_ship' => 'Siap kirim', 'shipping' => 'Diantar', 'done' => 'Selesai'];

        $log = $this->processorLog('gift', $g->id);

        return [
            'key' => "g{$g->id}",
            'id' => $g->id,
            'kind' => 'barang',
            'type' => $g->type,
            'name' => $participant?->name ?? '-',
            'whatsapp' => Mask::forAdmin($participant?->whatsapp),
            'prize' => $g->type === 'limited_edition' ? 'Limited edition' : 'Merchandise',
            'value' => null,
            'status' => $g->status,
            'label' => $labels[$g->status] ?? $g->status,
            'done' => $g->status === 'done',
            'at' => Waktu::wib($g->updated_at, 'd/m H:i'),
            'claim' => $g->claim?->claim_code,
            'claim_id' => $g->claim_id,
            'participant_id' => $g->claim?->participant_id,
            'outlet' => $g->claim?->outlet ? "{$g->claim->outlet->code} · {$g->claim->outlet->name}" : null,
            'area' => $g->area,
            'address' => $g->address,
            'shipped_at' => Waktu::wib($g->shipped_at, 'd M Y'),
            'completed_at' => Waktu::wib($g->completed_at, 'd M Y'),
            'wa' => Mask::waLink($participant?->whatsapp, WaTemplates::render('goods', ['nama' => $participant?->name])),
            'processed' => $g->status === 'done' ? [
                'by' => $log['by'] ?? '-',
                'at' => $log['at'] ?? null,
                'action' => 'Menandai selesai diterima',
                'reference' => null,
            ] : null,
        ];
    }

    /** Pulsa/kuota diisi admin (bukan mitra kuota lagi). */
    public function topupDone(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->isKuota() && $voucher->status === 'pending_process', 422);
        $voucher->update(['status' => 'done', 'processed_at' => now(), 'fail_reason' => null]);
        ActivityLogger::log('voucher.topup_done', 'voucher', $voucher->id, [], $request->user());

        return back()->with('status', 'Top up ditandai selesai.');
    }

    /** Nomor tidak bisa diisi: kembali ke peserta untuk diisi ulang; setelah batas salah perlu bantuan admin. */
    public function topupWrong(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->isKuota() && $voucher->status === 'pending_process', 422);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:160']]);
        $failed = $voucher->failed_attempts + 1;
        $max = (int) config('participant.destination_max_failures');
        $voucher->update([
            'failed_attempts' => $failed,
            'status' => $failed >= $max ? 'needs_admin' : 'rejected',
            'fail_reason' => ($data['reason'] ?? null) ?: 'Nomor tidak bisa diisi',
        ]);
        ActivityLogger::log('voucher.topup_wrong_number', 'voucher', $voucher->id, ['attempt' => $failed], $request->user());

        return back()->with('status', $failed >= $max ? 'Gagal ke-'.$failed.': masuk Perlu bantuan.' : 'Dikembalikan ke peserta untuk isi ulang nomor.');
    }

    /** Perlu bantuan: admin mendapat nomor yang benar lewat WhatsApp lalu mengembalikannya ke antrean. */
    public function helpResolve(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->status === 'needs_admin', 422);
        $data = $request->validate(
            ['destination' => ['required', 'string', 'regex:/^[0-9]{8,20}$/']],
            ['destination.required' => 'Isi nomor yang benar.', 'destination.regex' => 'Nomor hanya angka, 8 sampai 20 digit.'],
        );
        $voucher->update(['destination' => $data['destination'], 'status' => 'pending_process', 'fail_reason' => null]);
        ActivityLogger::log('voucher.help_resolved', 'voucher', $voucher->id, [], $request->user());

        return back()->with('status', 'Nomor diperbarui. Permintaan kembali ke antrean.');
    }

    public function tokenSuccess(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->type === 'token' && $voucher->status === 'pending_process', 422);
        $data = $request->validate(
            ['reference' => ['required', 'string', 'max:64']],
            ['reference.required' => 'Isi nomor referensi dari aggregator dulu.'],
        );

        $voucher->update(['status' => 'sent', 'reference' => $data['reference'], 'processed_at' => now(), 'fail_reason' => null]);
        $this->capFor($voucher->source === 'claim' ? $voucher->claim : null);
        ActivityLogger::log('token.sent', 'voucher', $voucher->id, ['reference' => $data['reference']], $request->user());

        return back()->with('status', 'Token listrik ditandai berhasil.');
    }

    public function tokenFail(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->type === 'token' && $voucher->status === 'pending_process', 422);
        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:160']],
            ['reason.required' => 'Tulis alasan gagal dulu.'],
        );

        $failed = $voucher->failed_attempts + 1;
        $max = (int) config('participant.destination_max_failures');
        $voucher->update([
            'failed_attempts' => $failed,
            'fail_reason' => $data['reason'],
            'status' => $failed >= $max ? 'needs_admin' : 'rejected',
        ]);
        ActivityLogger::log('token.failed', 'voucher', $voucher->id, ['reason' => $data['reason'], 'failed' => $failed], $request->user());

        return back()->with('status', $failed >= $max ? 'Gagal ke-'.$failed.': masuk daftar perlu bantuan admin.' : 'Token ditandai gagal. Peserta diminta mengisi ulang nomor.');
    }

    public function fuelContact(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->type === 'bensin' && $voucher->status === 'pending', 422);
        $voucher->update(['status' => 'contacted']);
        ActivityLogger::log('fuel.contacted', 'voucher', $voucher->id, [], $request->user());

        return back()->with('status', 'Peserta ditandai sudah dihubungi.');
    }

    public function fuelHandOver(Request $request, Voucher $voucher): RedirectResponse
    {
        abort_unless($voucher->type === 'bensin' && in_array($voucher->status, ['pending', 'contacted'], true), 422);
        $data = $request->validate(
            ['date' => ['required', 'date', 'before_or_equal:today'], 'recipient' => ['required', 'string', 'max:80']],
            ['date.required' => 'Isi tanggal serah.', 'recipient.required' => 'Isi nama penerima.'],
        );

        $voucher->update(['status' => 'handed_over', 'processed_at' => $data['date'], 'reference' => $data['recipient']]);
        $this->capFor($voucher->source === 'claim' ? $voucher->claim : null);
        ActivityLogger::log('fuel.handed_over', 'voucher', $voucher->id, $data, $request->user());

        return back()->with('status', 'Bensin tunai ditandai sudah diserahkan.');
    }

    public function giftShip(Request $request, Gift $gift): RedirectResponse
    {
        abort_unless(in_array($gift->type, AdminQueues::GIFT_TYPES, true) && $gift->status === 'ready_to_ship', 422);
        $gift->update(['status' => 'shipping', 'shipped_at' => now()]);
        ActivityLogger::log('gift.shipped', 'gift', $gift->id, [], $request->user());

        return back()->with('status', 'Benefit ditandai sedang dikirim.');
    }

    public function giftDone(Request $request, Gift $gift): RedirectResponse
    {
        abort_unless(in_array($gift->type, AdminQueues::GIFT_TYPES, true) && $gift->status === 'shipping', 422);
        $gift->update(['status' => 'done', 'completed_at' => now()]);
        $this->capFor($gift->type === 'merchandise' ? $gift->claim : null);
        ActivityLogger::log('gift.completed', 'gift', $gift->id, [], $request->user());

        return back()->with('status', 'Benefit ditandai selesai diterima.');
    }

    /** Export data pemenuhan. */
    public function export(Request $request): StreamedResponse
    {
        ExportGuard::authorizeAndLog($request, 'pemenuhan');
        $view = $request->query('lihat') === 'riwayat' ? 'riwayat' : 'antrean';
        $all = collect($this->rows($request, $view, (int) config('participant.destination_max_failures')))->flatten(1);

        return response()->streamDownload(function () use ($all) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Jenis', 'ID', 'Nama', 'WhatsApp', 'Benefit', 'Nilai', 'Status', 'Waktu', 'Klaim', 'Warung', 'Diproses oleh', 'Waktu proses', 'Aksi']);
            foreach ($all as $row) {
                fputcsv($out, [
                    $row['kind'], $row['id'], $row['name'], $row['whatsapp'], $row['prize'],
                    $row['value'], $row['label'], $row['at'], $row['claim'], $row['outlet'],
                    $row['processed']['by'] ?? null, $row['processed']['at'] ?? null, $row['processed']['action'] ?? null,
                ]);
            }
            fclose($out);
        }, $view === 'riwayat' ? 'pemenuhan-riwayat.csv' : 'pemenuhan.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Hadiah klaim selesai diproses admin. Cap sudah dihitung saat klaim, jadi ini hanya pengaman idempoten. */
    private function capFor(?Claim $claim): void
    {
        if ($claim) {
            app(RewardCreationService::class)->grantCap($claim);
        }
    }

    private function person($participant): array
    {
        return ['name' => $participant?->name ?? '-', 'whatsapp' => $participant?->whatsapp];
    }

    private function rupiah(int $value): string
    {
        return 'Rp'.number_format($value, 0, ',', '.');
    }
}
