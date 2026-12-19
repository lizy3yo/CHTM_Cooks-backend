<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ReplacementObligation extends Model
{
    /** Pieces a student brings back for each piece lost or broken, unless staff change it. */
    public const DEFAULT_RATIO = 3;
    public const MAX_RATIO = 10;

    protected $table = 'replacement_obligations';

    protected $fillable = [
        'borrow_request_id',
        'walk_in_transaction_id',
        'student_id',
        'borrower_name',
        'item_id',
        'item_name',
        'item_category',
        'quantity',
        'ratio',
        'unit_price',
        'type',
        'status',
        'amount',
        'amount_paid',
        'surplus_quantity',
        'resolution_type',
        'resolution_date',
        'resolution_notes',
        'payment_reference',
        'incident_date',
        'incident_notes',
        'due_date',
        'created_by',
        'updated_by'
    ];

    protected $casts = [
        'quantity' => 'integer',
        'ratio' => 'integer',
        'unit_price' => 'float',
        'amount' => 'integer',
        'amount_paid' => 'integer',
        'surplus_quantity' => 'integer',
        'resolution_date' => 'datetime',
        'incident_date' => 'datetime',
        'due_date' => 'datetime'
    ];

    public function borrowRequest(): BelongsTo
    {
        return $this->belongsTo(BorrowRequest::class, 'borrow_request_id');
    }

    public function walkIn(): BelongsTo
    {
        return $this->belongsTo(WalkInTransaction::class, 'walk_in_transaction_id');
    }

    /** True for a case opened from a walk-in rather than a request. */
    public function isWalkIn(): bool
    {
        return !empty($this->walk_in_transaction_id);
    }

    /**
     * The request number (REQ-1A2B3C) or walk-in reference (W-1A2B3C) the
     * case came from. Loads the walk-in when it is not loaded yet.
     */
    public function sourceCode(): ?string
    {
        if ($this->isWalkIn()) {
            return $this->walkIn?->reference;
        }
        return $this->borrow_request_id ? 'REQ-' . strtoupper(substr((string) $this->borrow_request_id, -6)) : null;
    }

    /** Who owes the pieces: the student's name, or the walk-in guest's. */
    public function borrowerName(string $fallback = 'Unknown Student'): string
    {
        $student = $this->student;
        if ($student) {
            $name = trim("{$student->first_name} {$student->last_name}");
            if ($name !== '') return $name;
        }
        return $this->borrower_name ?: $fallback;
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ReplacementObligationEvent::class, 'obligation_id')->orderByDesc('created_at')->orderByDesc('id');
    }
}
