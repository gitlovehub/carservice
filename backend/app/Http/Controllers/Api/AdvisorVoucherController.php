<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use App\Services\VoucherService;
use Illuminate\Http\JsonResponse;

class AdvisorVoucherController extends Controller
{
    public function index(VoucherService $vouchers): JsonResponse
    {
        $now = now();
        $available = Voucher::query()
            ->select([
                'id', 'code', 'name', 'description', 'discount_type', 'discount_value',
                'max_discount_amount', 'min_order_amount', 'usage_limit', 'starts_at', 'expires_at', 'status',
            ])
            ->where('status', Voucher::ACTIVE)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>=', $now))
            ->withCount([
                'redemptions as held_count' => fn ($query) => $query
                    ->where('status', VoucherRedemption::HELD)
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now)),
                'redemptions as consumed_count' => fn ($query) => $query->where('status', VoucherRedemption::CONSUMED),
            ])
            ->orderBy('expires_at')->orderBy('code')
            ->get()
            ->filter(fn (Voucher $voucher) => $vouchers->problemFor($voucher, (float) $voucher->min_order_amount) === null)
            ->map(fn (Voucher $voucher) => $voucher->only([
                'id', 'code', 'name', 'description', 'discount_type', 'discount_value',
                'max_discount_amount', 'min_order_amount', 'usage_limit', 'expires_at',
            ]))
            ->values();

        return response()->json(['data' => $available]);
    }
}
