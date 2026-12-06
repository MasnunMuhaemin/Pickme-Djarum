<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu percobaan membaca QR bungkus beserta hasilnya. */
class PackScan extends Model
{
    protected $fillable = ['participant_id', 'outlet_id', 'code', 'result', 'claim_id', 'device_id'];

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }
}
