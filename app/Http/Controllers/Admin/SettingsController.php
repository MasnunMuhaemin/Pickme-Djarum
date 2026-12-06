<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\Setting;
use App\Models\Slot;
use App\Support\ActivityLogger;
use App\Support\OpenPrizes;
use App\Support\ProgramParameters;
use App\Support\WaTemplates;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A7 Pengaturan: Tombol darurat di atas (bingkai merah), lalu parameter program bagian 3. Parameter yang bisa
 * diubah tersimpan di settings; tiap perubahan tercatat di log.
 */
class SettingsController extends Controller
{
    public function index(): Response
    {
        $slotsPerBoard = 25;
        $fixed = [
            ['label' => 'Jumlah titik', 'value' => Outlet::whereNull('archived_at')->count().' warung', 'stored' => 'Master data'],
            ['label' => 'Kotak per board', 'value' => "{$slotsPerBoard} (A1 sampai E5)", 'stored' => 'Tetap'],
            ['label' => 'Total kotak', 'value' => (string) Slot::count(), 'stored' => 'Turunan'],
            ['label' => 'Isi kotak (skema B)', 'value' => $this->prizeMix(), 'stored' => 'Generator'],
            ['label' => 'Kartu loyalti', 'value' => '10 cap, mystery gift di cap ke-5', 'stored' => 'Tetap'],
        ];

        $editable = collect(ProgramParameters::editable())->map(fn ($meta, $key) => [
            'key' => $key,
            'label' => $meta['label'],
            'unit' => $meta['unit'],
            'min' => $meta['min'],
            'max' => $meta['max'],
            'note' => $meta['note'] ?? null,
            'value' => (int) config($key),
            'stored' => ProgramParameters::isSaved($key) ? 'Pengaturan' : 'Bawaan',
        ])->values();

        return Inertia::render('admin/pengaturan', [
            'fixed' => $fixed,
            'parameters' => $editable,
            'paused' => Setting::programPaused(),
            'pauseReason' => Setting::get('program_pause_reason'),
            // Hadiah yang bisa didapat peserta saat ini (semua warung). null = semua hadiah.
            'openPrizes' => ['selected' => OpenPrizes::selected(), 'options' => OpenPrizes::options()],
            // Nomor WhatsApp admin (tujuan tombol bantuan, lupa/ubah PIN peserta dan mitra) dan link grup peserta.
            'contacts' => [
                'admin_whatsapp' => (string) config('participant.admin_whatsapp'),
                'whatsapp_group_url' => (string) config('participant.whatsapp_group_url'),
            ],
            // Teks pesan WhatsApp ke peserta; text = yang berlaku sekarang (bawaan bila belum diubah).
            'waTemplates' => collect(WaTemplates::all())->map(fn ($t, $key) => [
                'key' => $key, 'label' => $t['label'], 'tags' => $t['tags'], 'default' => $t['default'], 'text' => WaTemplates::text($key),
            ])->values(),
            'voucherLines' => implode('
', Setting::voucherLines()),
        ]);
    }

    /** Teks pesan WhatsApp ke peserta. Dikosongkan atau sama dengan bawaan = kembali ke teks bawaan. */
    public function updateWaTemplates(Request $request): RedirectResponse
    {
        $keys = array_keys(WaTemplates::all());
        $data = $request->validate(['templates' => ['required', 'array'], 'templates.*' => ['nullable', 'string', 'max:1000']]);
        $changed = [];
        foreach ($keys as $key) {
            if (! array_key_exists($key, $data['templates'])) {
                continue;
            }
            $text = trim((string) $data['templates'][$key]);
            $value = $text === WaTemplates::all()[$key]['default'] ? '' : $text;
            if ($value !== trim((string) Setting::get("wa_template.{$key}", ''))) {
                Setting::put("wa_template.{$key}", $value);
                $changed[] = $key;
            }
        }
        ActivityLogger::log('settings.wa_templates', 'settings', null, ['changed' => $changed], $request->user());

        return back()->with('status', $changed ? count($changed).' pesan WhatsApp disimpan.' : 'Tidak ada pesan yang berubah.');
    }

    /** Nomor WhatsApp admin dan link grup WhatsApp peserta; menimpa nilai di .env. */
    public function updateContacts(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'admin_whatsapp' => ['required', 'regex:/^62[1-9][0-9]{7,12}$/'],
            'whatsapp_group_url' => ['nullable', 'url', 'starts_with:https://chat.whatsapp.com/', 'max:200'],
        ], [
            'admin_whatsapp.required' => 'Isi nomor WhatsApp admin.',
            'admin_whatsapp.regex' => 'Tulis dengan awalan 62 tanpa + atau spasi, mis. 6281234567890.',
            'whatsapp_group_url.url' => 'Link grup harus diawali https://chat.whatsapp.com/.',
            'whatsapp_group_url.starts_with' => 'Link grup harus diawali https://chat.whatsapp.com/.',
        ]);
        $before = ['admin_whatsapp' => config('participant.admin_whatsapp'), 'whatsapp_group_url' => config('participant.whatsapp_group_url')];
        foreach (array_keys(ProgramParameters::CONTACTS) as $key) {
            Setting::put("contact.{$key}", (string) ($data[$key] ?? ''));
        }
        ActivityLogger::log('settings.contacts', 'settings', null, ['from' => $before, 'to' => $data], $request->user());

        return back()->with('status', 'Kontak WhatsApp disimpan.');
    }

    /** Hadiah yang bisa didapat peserta: semua hadiah, atau hanya yang dicentang (mis. hanya voucher galon). */
    public function updateOpenPrizes(Request $request): RedirectResponse
    {
        $valid = collect(OpenPrizes::options())->pluck('key')->all();
        $data = $request->validate([
            'all' => ['required', 'boolean'],
            'keys' => ['array'],
            'keys.*' => ['string', Rule::in($valid)],
        ]);
        $keys = $data['all'] ? null : array_values(array_unique($data['keys'] ?? []));
        if ($keys === []) {
            return back()->withErrors(['keys' => 'Centang minimal satu benefit, atau pilih Semua benefit.']);
        }
        $before = OpenPrizes::selected();
        OpenPrizes::save($keys);
        ActivityLogger::log('settings.open_prizes', 'settings', null, ['from' => $before, 'to' => $keys], $request->user());

        return back()->with('status', $keys === null ? 'Semua benefit dibuka untuk peserta.' : count($keys).' jenis benefit dibuka untuk peserta.');
    }

    /** Kalimat nyeleneh di gambar voucher: satu kalimat per baris. Gambar voucher memilih kalimat dari kode voucher. */
    public function updateVoucherLines(Request $request): RedirectResponse
    {
        $data = $request->validate(['lines' => ['required', 'string', 'max:5000']], ['lines.required' => 'Isi minimal satu kalimat.']);
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $data['lines']))));
        if (! $lines) {
            return back()->withErrors(['lines' => 'Isi minimal satu kalimat.']);
        }
        if (collect($lines)->contains(fn ($line) => mb_strlen($line) > 60)) {
            return back()->withErrors(['lines' => 'Tiap kalimat maksimal 60 karakter supaya muat di gambar voucher.']);
        }

        Setting::put('voucher_lines', implode('
', $lines));
        ActivityLogger::log('settings.voucher_lines', 'settings', null, ['count' => count($lines)], $request->user());

        return back()->with('status', count($lines).' kalimat voucher disimpan.');
    }

    public function update(Request $request): RedirectResponse
    {
        $meta = ProgramParameters::editable();
        $rules = collect($meta)->mapWithKeys(fn ($m, $key) => [
            'values.'.str_replace('.', '__', $key) => ['required', 'integer', "min:{$m['min']}", "max:{$m['max']}"],
        ])->all();
        $data = $request->validate($rules, ['*.required' => 'Wajib diisi.', '*.integer' => 'Harus angka.', '*.min' => 'Terlalu kecil.', '*.max' => 'Terlalu besar.']);

        $changes = [];
        foreach ($meta as $key => $m) {
            $new = (int) $data['values'][str_replace('.', '__', $key)];
            $old = (int) config($key);
            if ($new !== $old || ! ProgramParameters::isSaved($key)) {
                if ($new !== $old) {
                    $changes[$key] = ['from' => $old, 'to' => $new];
                }
                Setting::put("param.{$key}", $new);
                config([$key => $new]);
            }
        }

        if ($changes) {
            ActivityLogger::log('settings.updated', 'settings', null, $changes, $request->user());
        }

        return back()->with('status', $changes ? count($changes).' parameter diperbarui.' : 'Tidak ada perubahan.');
    }

    private function prizeMix(): string
    {
        // Isi papan yang sebenarnya (hasil generator): voucher, merchandise, limited edition.
        $byType = Slot::selectRaw('prize_type, count(*) as n')->groupBy('prize_type')->pluck('n', 'prize_type');
        $merch = (int) ($byType['merch'] ?? 0);
        $limited = (int) ($byType['limited'] ?? 0);
        $voucher = (int) $byType->sum() - $merch - $limited;

        return "{$voucher} voucher · {$merch} merchandise · {$limited} limited edition";
    }
}
