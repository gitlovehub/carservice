<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\Vehicle;
use App\Support\GarageDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class AdminMaintenanceHistoryController extends Controller
{
    private const STATUSES = [RepairOrder::COMPLETED, RepairOrder::HANDED_OVER];

    private const VEHICLE_RELATIONS = ['model:id,brand_id,name', 'model.brand:id,name'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            ...$this->paginationRules(),
            'search' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'service_id' => ['nullable', 'integer', 'min:1', 'exists:services,id'],
            'status' => ['nullable', Rule::in(self::STATUSES)],
        ]);

        $finished = $this->finishedOrders();
        $matching = clone $finished;

        if (isset($filters['date_from'])) {
            $matching->where('completed_at', '>=', GarageDay::start($filters['date_from']));
        }
        if (isset($filters['date_to'])) {
            $matching->where('completed_at', '<', GarageDay::start($filters['date_to'])->addDay());
        }
        if (isset($filters['status'])) {
            $matching->where('status', $filters['status']);
        }
        if (isset($filters['service_id'])) {
            $service = $filters['service_id'];
            $matching->where(fn (Builder $query) => $query
                ->whereHas('workItems', fn (Builder $items) => $items->where('service_id', $service))
                ->orWhereHas('invoice.items', fn (Builder $items) => $items->where('item_type', 'SERVICE')->where('service_id', $service)));
        }

        $matching->selectRaw('vehicle_id, COUNT(*) as visit_count, MAX(completed_at) as last_completed_at')->groupBy('vehicle_id');
        $vehicles = Vehicle::withTrashed()
            ->joinSub($matching, 'history', 'history.vehicle_id', '=', 'vehicles.id')
            ->select('vehicles.*', 'history.visit_count', 'history.last_completed_at')
            ->withCasts(['last_completed_at' => 'datetime'])
            ->with($this->vehicleRelations());

        if (isset($filters['search']) && trim($filters['search']) !== '') {
            $pattern = '%'.strtr(trim($filters['search']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $vehicles->where(fn (Builder $query) => $query
                ->whereRaw("vehicles.license_plate LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("vehicles.vin LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereHas('customer', fn (Builder $customer) => $customer->withTrashed()
                    ->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])));
        }

        $page = $vehicles->orderByDesc('history.last_completed_at')->orderByDesc('vehicles.id')
            ->paginate($filters['per_page'] ?? 10, page: $filters['page'] ?? 1)
            ->through(fn (Vehicle $vehicle) => [
                ...$this->vehicleRow($vehicle),
                'visit_count' => (int) $vehicle->visit_count,
                'last_completed_at' => $vehicle->last_completed_at?->toISOString(),
            ]);

        $month = now(GarageDay::TIMEZONE)->startOfMonth();
        $summary = $finished->selectRaw('COUNT(DISTINCT vehicle_id) as vehicles, COUNT(*) as visits')
            ->selectRaw('COUNT(CASE WHEN completed_at >= ? AND completed_at < ? THEN 1 END) as visits_this_month', [
                $month->copy()->utc(), $month->copy()->addMonth()->utc(),
            ])->toBase()->first();

        return response()->json([
            'data' => $page->items(),
            'meta' => $this->meta($page),
            'summary' => array_map('intval', (array) $summary),
            'services' => Service::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
        ]);
    }

    public function show(Request $request, string $vehicle): JsonResponse
    {
        $filters = $request->validate($this->paginationRules());
        $vehicle = Vehicle::withTrashed()->findOrFail($vehicle);
        $orders = $this->finishedOrders()->whereBelongsTo($vehicle);

        $page = $orders->with('invoice:id,repair_order_id,invoice_code,total_amount,status,voucher_code,voucher_snapshot')
            ->orderByDesc('completed_at')->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 10, page: $filters['page'] ?? 1)
            ->through(fn (RepairOrder $order) => $this->orderRow($order));
        abort_if($page->total() === 0, 404);

        return response()->json([
            'vehicle' => $this->vehicleRow($vehicle->load($this->vehicleRelations())),
            'data' => $page->items(),
            'meta' => $this->meta($page),
        ]);
    }

    public function order(string $vehicle, string $repairOrder): JsonResponse
    {
        $order = $this->finishedOrders()->where('vehicle_id', $vehicle)->with([
            'customer' => fn ($relation) => $relation->withTrashed()->select('id', 'full_name', 'phone'),
            'workItems.service:id,name',
            'workItems.technician:id,employee_id',
            'workItems.technician.employee:id,full_name',
            'assignments.technician:id,employee_id',
            'assignments.technician.employee:id,full_name',
            'usedParts.part:id,name,unit',
            'invoice.items.service:id,name',
        ])->findOrFail($repairOrder);

        $invoice = $order->invoice;
        $services = $order->workItems->pluck('service')
            ->concat($invoice?->items->where('item_type', 'SERVICE')->pluck('service') ?? [])
            ->filter()->unique('id')->values();

        return response()->json(['data' => [
            ...$this->orderRow($order),
            'customer' => $order->customer?->only(['id', 'full_name', 'phone']),
            'services' => $services->map(fn (Service $service) => $service->only(['id', 'name'])),
            'work_items' => $order->workItems->map(fn ($item) => [
                ...$item->only(['id', 'service_id', 'service_step_id', 'description', 'status', 'started_at', 'completed_at']),
                'technician' => $item->technician?->employee?->full_name,
            ]),
            'assignments' => $order->assignments->map(fn ($assignment) => [
                ...$assignment->only(['id', 'status', 'assigned_at']),
                'technician' => $assignment->technician?->employee?->full_name,
            ]),
            'used_parts' => $order->usedParts->map(fn ($part) => [
                ...$part->only(['id', 'work_item_id', 'quantity', 'unit_price', 'used_at']),
                'name' => $part->part?->name,
                'unit' => $part->part?->unit,
            ]),
            'invoice' => $invoice ? [
                ...$invoice->only([
                    'id', 'invoice_code', 'status', 'subtotal', 'discount_amount', 'total_amount',
                    'voucher_code', 'voucher_snapshot',
                ]),
                'items' => $invoice->items->map(fn ($item) => $item->only([
                    'id', 'item_type', 'description', 'quantity', 'unit_price', 'amount',
                ])),
            ] : null,
        ]]);
    }

    private function finishedOrders(): Builder
    {
        return RepairOrder::query()->whereIn('status', self::STATUSES);
    }

    private function vehicleRelations(): array
    {
        return [
            ...self::VEHICLE_RELATIONS,
            'customer' => fn ($relation) => $relation->withTrashed()->select('id', 'full_name', 'phone'),
        ];
    }

    private function vehicleRow(Vehicle $vehicle): array
    {
        return [
            ...$vehicle->only(['id', 'license_plate', 'vin']),
            'brand' => $vehicle->model?->brand?->name,
            'model' => $vehicle->model?->name,
            'customer' => $vehicle->customer?->only(['id', 'full_name', 'phone']),
            'is_deleted' => $vehicle->trashed(),
        ];
    }

    private function orderRow(RepairOrder $order): array
    {
        return [
            ...$order->only(['id', 'repair_order_code', 'status', 'mileage_received', 'received_at', 'completed_at', 'handed_over_at']),
            'invoice' => $order->invoice?->only([
                'id', 'invoice_code', 'total_amount', 'status', 'voucher_code', 'voucher_snapshot',
            ]),
        ];
    }

    private function paginationRules(): array
    {
        return [
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:2147483647'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ];
    }

    private function meta(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }
}
