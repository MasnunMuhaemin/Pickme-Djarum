<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** QR di bungkus rokok: satu kode untuk satu klaim di warung pemiliknya. */
class PackCode extends Model
{
    protected $fillable = ['code', 'outlet_id', 'batch', 'status', 'claim_id', 'participant_id', 'used_at'];

    protected $casts = ['used_at' => 'datetime'];

    public function outlet(): BelongsTo
    {
        return $this->belongsTo(Outlet::class);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(Claim::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }
}
