<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\Slot;
use App\Models\VoucherType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Hadiah yang sedang dibuka untuk peserta (CMS Pengaturan), berlaku di semua warung. Papan fisik tetap 25 hadiah;
 * pengaturan ini menentukan kotak mana yang didahulukan sistem saat klaim. Bila kotak yang dibuka sudah habis di
 * sebuah warung, sistem memakai sisa kotak lain. Kosong (bawaan) = semua hadiah.
 * Kunci: "merch", "limited", atau "type:<id jenis voucher>".
 */
class OpenPrizes
{
    public const KEY = 'open_prizes';

    /** @return list<string>|null null = semua hadiah dibuka */
    public static function selected(): ?array
    {
        $saved = json_decode((string) Setting::get(self::KEY, ''), true);

        return is_array($saved) ? array_values(array_filter($saved, 'is_string')) : null;
    }

    /** @param  list<string>|null  $keys */
    public static function save(?array $keys): void
    {
        Setting::put(self::KEY, $keys === null ? '' : json_encode(array_values($keys)));
    }

    /** Batasi query slot ke hadiah yang sedang dibuka. */
    public static function scope(Builder|Relation $slots): Builder|Relation
    {
        $keys = self::selected();
        if ($keys === null) {
            return $slots;
        }
        $kinds = array_values(array_intersect($keys, ['merch', 'limited']));
        $typeIds = collect($keys)->filter(fn ($k) => str_starts_with($k, 'type:'))->map(fn ($k) => (int) substr($k, 5))->values()->all();

        return $slots->where(fn ($q) => $q->whereIn('prize_type', $kinds ?: ['-'])->orWhereIn('voucher_type_id', $typeIds ?: [0]));
    }

    public static function allows(Slot $slot): bool
    {
        $keys = self::selected();

        return $keys === null
            || in_array($slot->prize_type, $keys, true)
            || ($slot->voucher_type_id && in_array("type:{$slot->voucher_type_id}", $keys, true));
    }

    /**
     * Pilihan di CMS beserta sisa kotak yang belum dipakai di semua papan.
     *
     * @return list<array{key: string, label: string, left: int}>
     */
    public static function options(): array
    {
        $left = Slot::where('status', '!=', 'used');
        $byKind = (clone $left)->selectRaw('prize_type, count(*) as n')->groupBy('prize_type')->pluck('n', 'prize_type');
        $byType = (clone $left)->whereNotNull('voucher_type_id')->selectRaw('voucher_type_id, count(*) as n')->groupBy('voucher_type_id')->pluck('n', 'voucher_type_id');

        return [
            ['key' => 'merch', 'label' => 'Merchandise', 'left' => (int) ($byKind['merch'] ?? 0)],
            ['key' => 'limited', 'label' => 'Limited edition', 'left' => (int) ($byKind['limited'] ?? 0)],
            ...VoucherType::with('partner')->orderBy('name')->get()->map(fn (VoucherType $t) => [
                'key' => "type:{$t->id}",
                'label' => $t->name.($t->partner?->name ? " · {$t->partner->name}" : ($t->partner_label ? " · {$t->partner_label}" : '')),
                'left' => (int) ($byType[$t->id] ?? 0),
            ])->all(),
        ];
    }
}
