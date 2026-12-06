<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Mitra penukar voucher (PRD bagian 12): warung titik, penjual pulsa/kuota, atau mitra voucher lain. */
class Partner extends Model
{
    protected $fillable = ['name', 'type', 'area_id', 'outlet_id', 'whatsapp', 'address', 'maps_url', 'pin_hash', 'status', 'last_login_at', 'lat', 'lng', 'archived_at'];

    protected $casts = ['last_login_at' => 'datetime', 'archived_at' => 'datetime'];

    protected $hidden = ['pin_hash'];

    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /** Hanya untuk jenis outlet: warung titik pemilik akun ini. */
    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(Voucher::class);
    }

    public function voucherTypes(): HasMany
    {
        return $this->hasMany(VoucherType::class);
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(PartnerPayout::class);
    }

    /**
     * Voucher warung yang diklaim sebelum warung ini punya akun tersimpan tanpa mitra dan tidak bisa ditukar di mana pun.
     * Serahkan ke akun warung ini. Pulsa/kuota (diisi admin) dan voucher mystery tidak ikut.
     */
    public function adoptOutletVouchers(): int
    {
        if ($this->type !== 'outlet' || ! $this->outlet_id) {
            return 0;
        }

        return Voucher::whereNull('partner_id')->where('type', 'voucher')->where('source', 'claim')->whereNull('mystery_prize_id')
            ->whereDoesntHave('voucherType', fn ($q) => $q->where('fulfillment', 'kuota'))
            ->whereHas('claim', fn ($q) => $q->where('outlet_id', $this->outlet_id))
            ->update(['partner_id' => $this->id]);
    }
}
