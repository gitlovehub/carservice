<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quotation;
use App\Models\RepairOrder;
use App\Services\QuotationEmailReviewService;
use App\Services\RepairOrderService;
use App\Support\GarageDay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuotationController extends Controller
{
    public function __construct(private readonly RepairOrderService $service) {}

    /**
     * GET /api/quotations?status=A,B&search=&from=Y-m-d&to=Y-m-d&per_page=
     * Trang "Báo giá & phê duyệt" của cố vấn: lọc trạng thái, tìm theo mã báo giá / mã phiếu / biển số / tên / SĐT khách,
     * khoảng ngày lập; kèm `counts` theo trạng thái (cùng phạm vi tìm kiếm + ngày) cho thẻ số liệu.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'string', 'max:200'],
            'search' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);
        $base = Quotation::query();

        if (! empty($filters['from'])) {
            $base->where('created_at', '>=', GarageDay::start($filters['from']));
        }
        if (! empty($filters['to'])) {
            $base->where('created_at', '<=', GarageDay::end($filters['to']));
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
            $base->where(fn ($q) => $q->where('quotation_code', 'like', $like)
                ->orWhereHas('repairOrder', fn ($o) => $o->where('repair_order_code', 'like', $like)
                    ->orWhereHas('vehicle', fn ($v) => $v->where('license_plate', 'like', $like))
                    ->orWhereHas('customer', fn ($c) => $c->where('full_name', 'like', $like)->orWhere('phone', 'like', $like))));
        }

        $counts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);

        $statuses = array_values(array_filter(explode(',', (string) ($filters['status'] ?? ''))));
        $page = (clone $base)
            ->with([
                'repairOrder:id,repair_order_code,status,customer_id,vehicle_id',
                'repairOrder.customer:id,full_name,phone',
                'repairOrder.vehicle:id,license_plate,model_id',
                'repairOrder.vehicle.model:id,brand_id,name',
                'repairOrder.vehicle.model.brand:id,name',
            ])
            ->withCount('items')
            ->withSum([
                'items as approved_items_subtotal' => fn ($query) => $query->where('is_approved', true),
            ], 'amount')
            ->when($statuses, fn ($q) => $q->whereIn('status', $statuses))
            ->latest()->latest('id')
            ->paginate($filters['per_page'] ?? 20);

        return response()->json([...$page->toArray(), 'counts' => $counts]);
    }

    /** Hạng mục bắt buộc (PO 19/11): đánh dấu thì phải có lý do để khách hiểu vì sao không bỏ được. */
    private const REQUIRED_RULES = [
        'items.*.is_required' => ['nullable', 'boolean'],
        'items.*.required_reason' => ['nullable', 'string', 'max:255', 'required_if_accepted:items.*.is_required'],
    ];

    public function store(Request $request, RepairOrder $repairOrder): JsonResponse
    {
        $this->authorize('create', Quotation::class);
        $this->authorize('update', $repairOrder);

        $data = $request->validate([
            'voucher_id' => ['nullable', 'integer', 'exists:vouchers,id'],
            'valid_until' => ['nullable', 'date'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'in:SERVICE,PART'],
            'items.*.service_id' => ['nullable', 'integer', 'exists:services,id', 'required_if:items.*.item_type,SERVICE'],
            'items.*.part_id' => ['nullable', 'integer', 'exists:parts,id', 'required_if:items.*.item_type,PART'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            ...self::REQUIRED_RULES,
            // P3: SUPPLEMENT = phát sinh khi đang sửa (bắt buộc lý do).
            'type' => ['nullable', 'string', 'in:'.Quotation::TYPE_INITIAL.','.Quotation::TYPE_SUPPLEMENT],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:type,'.Quotation::TYPE_SUPPLEMENT],
            'stays_overnight' => ['sometimes', 'boolean'],
        ], [
            'voucher_id.integer' => 'Voucher không hợp lệ.',
            'voucher_id.exists' => 'Voucher không tồn tại.',
        ]);

        $advisor = $request->user()->employee;

        $quotation = $this->service->createQuotation(
            $repairOrder, $advisor, $data['items'], 0, $data['valid_until'] ?? null,
            $data['type'] ?? Quotation::TYPE_INITIAL, $data['reason'] ?? null,
            (bool) ($data['stays_overnight'] ?? false), $data['voucher_id'] ?? null,
        );

        return response()->json($quotation, 201);
    }

    /** P5 — POST /repair-orders/{id}/quick-quotation: báo giá niêm yết cho dịch vụ nhanh (bỏ chẩn đoán). */
    public function quick(Request $request, RepairOrder $repairOrder): JsonResponse
    {
        $this->authorize('create', Quotation::class);
        $this->authorize('update', $repairOrder);
        $data = $request->validate([
            'service_ids' => ['required', 'array', 'min:1', 'max:10'],
            'service_ids.*' => ['integer', 'distinct', 'exists:services,id'],
            'voucher_id' => ['prohibited'],
        ], [
            'voucher_id.prohibited' => 'Báo giá nhanh không áp dụng voucher.',
        ]);
        $advisor = $request->user()->employee;
        abort_if($advisor === null, 403);

        return response()->json($this->service->createQuickQuotation($repairOrder, $advisor, $data['service_ids'], $request->user()), 201);
    }

    /** PUT /quotations/{id} — sửa báo giá nháp và voucher. Đã gửi khách thì không sửa. */
    public function update(Request $request, Quotation $quotation): JsonResponse
    {
        $this->authorize('update', $quotation);
        $data = $request->validate([
            'voucher_id' => ['nullable', 'integer', 'exists:vouchers,id'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_type' => ['required', 'string', 'in:SERVICE,PART'],
            'items.*.service_id' => ['nullable', 'integer', 'exists:services,id', 'required_if:items.*.item_type,SERVICE'],
            'items.*.part_id' => ['nullable', 'integer', 'exists:parts,id', 'required_if:items.*.item_type,PART'],
            'items.*.description' => ['nullable', 'string'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            ...self::REQUIRED_RULES,
            'stays_overnight' => ['sometimes', 'boolean'],
        ], [
            'voucher_id.integer' => 'Voucher không hợp lệ.',
            'voucher_id.exists' => 'Voucher không tồn tại.',
        ]);
        $advisor = $request->user()->employee;
        abort_if($advisor === null, 403);

        return response()->json($this->service->updateDraftQuotation(
            $quotation, $advisor, $data['items'], 0,
            array_key_exists('stays_overnight', $data) ? (bool) $data['stays_overnight'] : null,
            $data['voucher_id'] ?? null,
        ));
    }

    public function send(Request $request, Quotation $quotation, QuotationEmailReviewService $emailReview): JsonResponse
    {
        $this->authorize('update', $quotation);

        $quotation = $this->service->sendQuotation($quotation, $request->user());
        // Khách đã đồng ý nhận báo giá qua email lúc đặt lịch → gửi mail kèm link duyệt (không cần đăng nhập).
        $emailedTo = $emailReview->sendIfConsented($quotation);

        return response()->json([...$quotation->toArray(), 'emailed_to' => $emailedTo]);
    }

    // Không có hành động "respond" cho nhân viên: khách tự duyệt qua
    // CustomerRepairOrderController::respondQuotation (POST /me/quotations/{id}/respond).
}
