<?php

namespace App\Models;

use App\Services\VoucherService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use InvalidArgumentException;

#[Fillable([
    'quotation_code', 'repair_order_id', 'advisor_id', 'version', 'subtotal',
    'discount_amount', 'total_amount', 'status', 'valid_until', 'customer_response_at',
    'type', 'parent_quotation_id', 'reason', 'stays_overnight', 'voucher_id',
    'voucher_code', 'voucher_snapshot',
])]
class Quotation extends Model
{
    protected $appends = ['approved_subtotal', 'approved_discount', 'approved_net'];

    protected $hidden = ['approved_items_subtotal'];

    /** Báo giá gốc; một bản INITIAL mới (version cao hơn) thay thế bản INITIAL cũ (báo giá lại). */
    public const TYPE_INITIAL = 'INITIAL';

    /** Báo giá phát sinh khi đang sửa; cộng thêm vào INITIAL đang hiệu lực, không thay thế. */
    public const TYPE_SUPPLEMENT = 'SUPPLEMENT';

    public const DRAFT = 'DRAFT';

    public const SENT = 'SENT';

    public const APPROVED = 'APPROVED';

    public const PARTIALLY_APPROVED = 'PARTIALLY_APPROVED';

    public const REJECTED = 'REJECTED';

    public const CANCELLED = 'CANCELLED';

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'valid_until' => 'datetime',
            'customer_response_at' => 'datetime',
            'stays_overnight' => 'boolean',
            'voucher_snapshot' => 'array',
        ];
    }

    public function repairOrder(): BelongsTo
    {
        return $this->belongsTo(RepairOrder::class);
    }

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'advisor_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    public function redemption(): HasOne
    {
        return $this->hasOne(VoucherRedemption::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    public function confirmations(): MorphMany
    {
        return $this->morphMany(CustomerConfirmation::class, 'confirmable');
    }

    public function recalculateTotals(): void
    {
        $subtotal = $this->items()->sum('amount');
        $this->subtotal = $subtotal;
        $this->total_amount = $subtotal - $this->discount_amount;
        $this->save();
    }

    public function discountForApproved(float $approvedSubtotal): float
    {
        $approvedSubtotal = max(0, $approvedSubtotal);
        $snapshot = $this->voucher_snapshot;

        if (! is_array($snapshot)) {
            return (float) round(min((float) $this->discount_amount, $approvedSubtotal), 0, PHP_ROUND_HALF_UP);
        }

        if (! array_key_exists('min_order_amount', $snapshot) || ! is_numeric($snapshot['min_order_amount'])) {
            throw new InvalidArgumentException('Snapshot voucher thiếu ngưỡng đơn hàng hợp lệ.');
        }

        // Chính sách hiện tại: nếu phần khách duyệt thấp hơn ngưỡng tối thiểu trong snapshot thì mất giảm giá.
        if ($approvedSubtotal < (float) $snapshot['min_order_amount']) {
            return 0;
        }

        return app(VoucherService::class)->discountFor($snapshot, $approvedSubtotal);
    }

    public function getApprovedSubtotalAttribute(): float
    {
        if (array_key_exists('approved_items_subtotal', $this->attributes)) {
            return (float) $this->attributes['approved_items_subtotal'];
        }
        if ($this->relationLoaded('items')) {
            return round((float) $this->items->where('is_approved', true)->sum('amount'), 2);
        }

        return round((float) $this->items()->where('is_approved', true)->sum('amount'), 2);
    }

    public function getApprovedDiscountAttribute(): float
    {
        return $this->discountForApproved((float) $this->approved_subtotal);
    }

    public function getApprovedNetAttribute(): float
    {
        return round(max(0, (float) $this->approved_subtotal - (float) $this->approved_discount), 2);
    }
}
