<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'voucher_id', 'quotation_id', 'invoice_id', 'status', 'held_at',
    'expires_at', 'consumed_at', 'released_at', 'release_reason',
])]
class VoucherRedemption extends Model
{
    public const HELD = 'HELD';

    public const CONSUMED = 'CONSUMED';

    public const RELEASED = 'RELEASED';

    public const REASON_REJECTED = 'REJECTED';

    public const REASON_CANCELLED = 'CANCELLED';

    public const REASON_REPLACED = 'REPLACED';

    public const REASON_REPAIR_ORDER_CLOSED = 'REPAIR_ORDER_CLOSED';

    public const REASON_EXPIRED = 'EXPIRED';

    public const REASON_NO_DISCOUNT = 'NO_DISCOUNT';

    protected function casts(): array
    {
        return [
            'held_at' => 'datetime',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
