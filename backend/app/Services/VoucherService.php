<?php

namespace App\Services;

use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Invoice;
use App\Models\Quotation;
use App\Models\RepairOrder;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class VoucherService
{
    public function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    public function problemFor(Voucher $voucher, float $subtotal, ?int $exceptQuotationId = null): ?string
    {
        $code = $voucher->code;
        $now = now();

        if ($voucher->status !== Voucher::ACTIVE) {
            return "Voucher “{$code}” hiện không hoạt động.";
        }
        if ($voucher->starts_at !== null && $voucher->starts_at->isAfter($now)) {
            return "Voucher “{$code}” chưa bắt đầu áp dụng.";
        }
        if ($voucher->expires_at !== null && $voucher->expires_at->isBefore($now)) {
            return "Voucher “{$code}” đã hết hạn.";
        }
        if ($subtotal < (float) $voucher->min_order_amount) {
            return "Tổng tiền báo giá chưa đạt mức tối thiểu để dùng voucher “{$code}”.";
        }
        if ($voucher->usage_limit !== null && $this->activeOccupancy($voucher, $exceptQuotationId) >= (int) $voucher->usage_limit) {
            return "Voucher “{$code}” đã hết lượt sử dụng.";
        }

        return null;
    }

    /**
     * @param  Voucher|array<string, mixed>  $snapshotOrVoucher
     */
    public function discountFor(Voucher|array $snapshotOrVoucher, float $base): float
    {
        if ($snapshotOrVoucher instanceof Voucher) {
            $type = $snapshotOrVoucher->discount_type;
            $value = $snapshotOrVoucher->discount_value;
            $maximum = $snapshotOrVoucher->max_discount_amount;
        } else {
            if (! array_key_exists('discount_type', $snapshotOrVoucher)
                || ! array_key_exists('discount_value', $snapshotOrVoucher)
                || ! array_key_exists('max_discount_amount', $snapshotOrVoucher)) {
                throw new InvalidArgumentException('Snapshot voucher thiếu dữ liệu giảm giá.');
            }
            $type = $snapshotOrVoucher['discount_type'];
            $value = $snapshotOrVoucher['discount_value'];
            $maximum = $snapshotOrVoucher['max_discount_amount'];
        }

        if (! is_numeric($value) || ($maximum !== null && ! is_numeric($maximum))) {
            throw new InvalidArgumentException('Snapshot voucher có dữ liệu giảm giá không hợp lệ.');
        }

        $base = max(0, $base);
        $discount = match ($type) {
            Voucher::PERCENT => $base * (float) $value / 100,
            Voucher::FIXED => (float) $value,
            default => throw new InvalidArgumentException('Snapshot voucher có loại giảm giá không hợp lệ.'),
        };

        if ($type === Voucher::PERCENT && $maximum !== null) {
            $discount = min($discount, (float) $maximum);
        }

        return (float) round(min($base, max(0, $discount)), 0, PHP_ROUND_HALF_UP);
    }

    /**
     * @return array{code: string, name: string, discount_type: string, discount_value: string, max_discount_amount: string|null, min_order_amount: string}
     */
    public function snapshotOf(Voucher $voucher): array
    {
        return [
            'code' => $voucher->code,
            'name' => $voucher->name,
            'discount_type' => $voucher->discount_type,
            'discount_value' => (string) $voucher->discount_value,
            'max_discount_amount' => $voucher->max_discount_amount === null ? null : (string) $voucher->max_discount_amount,
            'min_order_amount' => (string) $voucher->min_order_amount,
        ];
    }

    public function activeOccupancy(Voucher $voucher, ?int $exceptQuotationId = null): int
    {
        $attributes = $voucher->getAttributes();
        if ($exceptQuotationId === null
            && array_key_exists('held_count', $attributes)
            && array_key_exists('consumed_count', $attributes)) {
            return (int) $attributes['held_count'] + (int) $attributes['consumed_count'];
        }

        $now = now();

        return (int) VoucherRedemption::query()
            ->where('voucher_id', $voucher->id)
            ->when($exceptQuotationId !== null, fn ($query) => $query->where('quotation_id', '!=', $exceptQuotationId))
            ->where(fn ($query) => $query
                ->where('status', VoucherRedemption::CONSUMED)
                ->orWhere(fn ($held) => $held
                    ->where('status', VoucherRedemption::HELD)
                    ->where(fn ($active) => $active->whereNull('expires_at')->orWhere('expires_at', '>', $now))))
            ->count();
    }

    public function applyToDraft(Quotation $quotation, ?int $voucherId): void
    {
        if ($quotation->type === Quotation::TYPE_SUPPLEMENT && $voucherId !== null) {
            throw InvalidStatusTransitionException::because('Báo giá phát sinh không áp dụng voucher.');
        }

        if ($voucherId === null) {
            $quotation->voucher_id = null;
            $quotation->voucher_code = null;
            $quotation->voucher_snapshot = null;
            $quotation->discount_amount = 0;
            $quotation->recalculateTotals();

            return;
        }

        $voucher = Voucher::query()->lockForUpdate()->find($voucherId);
        if (! $voucher) {
            throw InvalidStatusTransitionException::because('Voucher không tồn tại.');
        }
        if ($problem = $this->problemFor($voucher, (float) $quotation->subtotal, (int) $quotation->id)) {
            throw InvalidStatusTransitionException::because($problem);
        }

        $quotation->voucher_id = $voucher->id;
        $quotation->voucher_code = null;
        $quotation->voucher_snapshot = null;
        $quotation->discount_amount = $this->discountFor($voucher, (float) $quotation->subtotal);
        $quotation->recalculateTotals();
    }

    public function holdOnSend(Quotation $quotation): Quotation
    {
        $voucherId = $quotation->voucher_id === null ? null : (int) $quotation->voucher_id;
        $voucher = $voucherId === null
            ? null
            : Voucher::query()->lockForUpdate()->find($voucherId);

        // Keep the repair-order lock before the quotation to match closeRepairOrder; voucher stays first.
        $repairOrder = RepairOrder::query()->lockForUpdate()->findOrFail($quotation->repair_order_id);
        $locked = Quotation::query()->lockForUpdate()->findOrFail($quotation->id);
        $locked->setRelation('repairOrder', $repairOrder);
        if ($locked->status !== Quotation::DRAFT) {
            throw InvalidStatusTransitionException::because('Chỉ gửi được báo giá đang ở trạng thái DRAFT.');
        }
        if (($locked->voucher_id === null ? null : (int) $locked->voucher_id) !== $voucherId) {
            throw InvalidStatusTransitionException::because('Voucher của báo giá vừa thay đổi. Vui lòng tải lại và thử lại.');
        }

        if ($voucherId === null) {
            $locked->voucher_code = null;
            $locked->voucher_snapshot = null;
            $locked->discount_amount = 0;
            $locked->recalculateTotals();

            return $locked;
        }
        if (! $voucher) {
            throw InvalidStatusTransitionException::because('Voucher không tồn tại.');
        }
        if ($locked->type === Quotation::TYPE_SUPPLEMENT) {
            throw InvalidStatusTransitionException::because('Báo giá phát sinh không áp dụng voucher.');
        }
        if ($problem = $this->problemFor($voucher, (float) $locked->subtotal, (int) $locked->id)) {
            throw InvalidStatusTransitionException::because($problem);
        }

        $locked->voucher_code = $voucher->code;
        $locked->voucher_snapshot = $this->snapshotOf($voucher);
        $locked->discount_amount = $this->discountFor($voucher, (float) $locked->subtotal);
        $locked->recalculateTotals();

        $redemption = VoucherRedemption::query()
            ->where('quotation_id', $locked->id)
            ->lockForUpdate()
            ->first();
        if ($redemption?->status === VoucherRedemption::CONSUMED) {
            throw InvalidStatusTransitionException::because('Lượt voucher của báo giá này đã được sử dụng.');
        }

        $attributes = [
            'voucher_id' => $voucher->id,
            'invoice_id' => null,
            'status' => VoucherRedemption::HELD,
            'held_at' => now(),
            'expires_at' => $locked->valid_until,
            'consumed_at' => null,
            'released_at' => null,
            'release_reason' => null,
        ];
        if ($redemption) {
            $redemption->update($attributes);
        } else {
            VoucherRedemption::query()->create([
                ...$attributes,
                'quotation_id' => $locked->id,
            ]);
        }

        return $locked;
    }

    public function release(Quotation $quotation, string $reason): void
    {
        $redemption = VoucherRedemption::query()
            ->where('quotation_id', $quotation->id)
            ->lockForUpdate()
            ->first();

        if ($redemption) {
            $this->releaseRedemption($redemption, $reason);
        }
    }

    public function consumeOnInvoice(Quotation $quotation, Invoice $invoice): void
    {
        if ($quotation->voucher_id === null) {
            return;
        }

        $voucher = Voucher::query()->lockForUpdate()->find($quotation->voucher_id);
        if (! $voucher) {
            throw InvalidStatusTransitionException::because('Không tìm thấy voucher của báo giá khi xuất hóa đơn.');
        }

        $redemption = VoucherRedemption::query()
            ->where('quotation_id', $quotation->id)
            ->lockForUpdate()
            ->first();
        if (! $redemption) {
            throw InvalidStatusTransitionException::because('Không tìm thấy lượt giữ chỗ voucher của báo giá.');
        }

        if ((float) $invoice->discount_amount <= 0) {
            $this->releaseRedemption($redemption, VoucherRedemption::REASON_NO_DISCOUNT);

            return;
        }

        if ($redemption->status === VoucherRedemption::CONSUMED && (int) $redemption->invoice_id === (int) $invoice->id) {
            return;
        }
        if ($redemption->status !== VoucherRedemption::HELD) {
            throw InvalidStatusTransitionException::because('Lượt voucher không còn được giữ chỗ để xuất hóa đơn.');
        }

        $redemption->update([
            'status' => VoucherRedemption::CONSUMED,
            'invoice_id' => $invoice->id,
            'consumed_at' => now(),
            'released_at' => null,
            'release_reason' => null,
        ]);
    }

    public function reacquireIfLapsed(Quotation $quotation): void
    {
        if ($quotation->voucher_id === null) {
            return;
        }

        $voucher = Voucher::query()->lockForUpdate()->find($quotation->voucher_id);
        if (! $voucher) {
            throw InvalidStatusTransitionException::because('Không tìm thấy voucher để giữ lại lượt đã hết hạn.');
        }

        $redemption = VoucherRedemption::query()
            ->where('quotation_id', $quotation->id)
            ->lockForUpdate()
            ->first();
        if (! $redemption || (int) $redemption->voucher_id !== (int) $voucher->id) {
            throw InvalidStatusTransitionException::because('Không tìm thấy lượt voucher đã giữ cho báo giá này.');
        }

        if ($redemption->status === VoucherRedemption::HELD) {
            if ($redemption->expires_at === null) {
                return;
            }
            if ($redemption->expires_at->isAfter(now())) {
                $redemption->update(['expires_at' => null]);

                return;
            }
            $this->releaseRedemption($redemption, VoucherRedemption::REASON_EXPIRED);
        }
        if ($redemption->status !== VoucherRedemption::RELEASED
            || $redemption->release_reason !== VoucherRedemption::REASON_EXPIRED) {
            throw InvalidStatusTransitionException::because('Lượt voucher của báo giá không thể giữ lại.');
        }

        if ($voucher->usage_limit !== null && $this->activeOccupancy($voucher, (int) $quotation->id) >= (int) $voucher->usage_limit) {
            throw InvalidStatusTransitionException::because('Voucher đã hết lượt giữ chỗ. Vui lòng liên hệ cố vấn để được báo giá lại.');
        }
        if ($quotation->repairOrder()->value('status') === RepairOrder::CLOSED) {
            throw InvalidStatusTransitionException::because('Phiếu sửa chữa đã đóng, không thể duyệt lại báo giá.');
        }

        $redemption->update([
            'status' => VoucherRedemption::HELD,
            'held_at' => now(),
            'expires_at' => null,
            'consumed_at' => null,
            'released_at' => null,
            'release_reason' => null,
        ]);
    }

    public function releaseExpiredHolds(): int
    {
        $released = 0;

        VoucherRedemption::query()
            ->where('status', VoucherRedemption::HELD)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($redemptions) use (&$released): void {
                foreach ($redemptions as $redemption) {
                    $didRelease = DB::transaction(function () use ($redemption): bool {
                        $locked = VoucherRedemption::query()->lockForUpdate()->find($redemption->id);
                        if (! $locked
                            || $locked->status !== VoucherRedemption::HELD
                            || $locked->expires_at === null
                            || $locked->expires_at->isAfter(now())) {
                            return false;
                        }

                        $this->releaseRedemption($locked, VoucherRedemption::REASON_EXPIRED);

                        return true;
                    });
                    $released += (int) $didRelease;
                }
            });

        return $released;
    }

    private function releaseRedemption(VoucherRedemption $redemption, string $reason): void
    {
        if ($redemption->status !== VoucherRedemption::HELD) {
            return;
        }

        $redemption->update([
            'status' => VoucherRedemption::RELEASED,
            'released_at' => now(),
            'release_reason' => $reason,
        ]);
    }
}
