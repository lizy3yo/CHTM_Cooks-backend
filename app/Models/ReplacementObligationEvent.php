<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One step in a replacement case, naming who took it. */
class ReplacementObligationEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'replacement_obligation_events';

    protected $fillable = [
        'obligation_id',
        'type',
        'actor_id',
        'actor_name',
        'actor_role',
        'quantity',
        'unit_price',
        'total_value',
        'old_value',
        'new_value',
        'note',
        'reference',
        'photo_url',
        'created_at',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'unit_price' => 'float',
        'total_value' => 'float',
        'created_at' => 'datetime',
    ];

    public function obligation(): BelongsTo
    {
        return $this->belongsTo(ReplacementObligation::class, 'obligation_id');
    }
}
