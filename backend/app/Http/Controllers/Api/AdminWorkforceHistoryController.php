<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Service;
use App\Models\TechnicianProfile;
use App\Models\Vehicle;
use App\Models\WorkItemAssignment;
use App\Models\WorkItemAssignmentEvent;
use App\Services\WorkforceHistoryService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use stdClass;

class AdminWorkforceHistoryController extends Controller
{
    public function __construct(private readonly WorkforceHistoryService $history) {}

    public function vehicles(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $rows = $this->history->rows($filters);
        $page = $this->groupPage($this->history->totals($rows)
            ->selectRaw('vehicle_id, MAX(license_plate) as license_plate, MAX(brand) as brand, MAX(model) as model,
                MAX(customer_name) as customer_name, MAX(vehicle_deleted_at) as deleted_at')
            ->groupBy('vehicle_id')->orderByDesc('latest_record_at')->orderByDesc('vehicle_id'), $filters, 'vehicle_id')
            ->through(fn (stdClass $row) => [
                ...$this->history->formatTotals($row),
                'id' => (int) $row->vehicle_id,
                'license_plate' => $row->license_plate,
                'brand' => $row->brand,
                'model' => $row->model,
                'customer_name' => $row->customer_name,
                'is_deleted' => $row->deleted_at !== null,
            ]);

        return response()->json($this->result($page));
    }

    public function technicians(Request $request): JsonResponse
    {
        $filters = $this->filters($request);
        $page = $this->groupPage($this->history->totals($this->history->rows($filters))->selectRaw('technician_id')
            ->groupBy('technician_id')->orderByDesc('latest_record_at')->orderByDesc('technician_id'), $filters, 'technician_id');
        $profiles = TechnicianProfile::query()->with(['employee:id,full_name,status', 'specialties:id,name,is_active'])
            ->whereKey(collect($page->items())->pluck('technician_id')->all())->get()->keyBy('id');
        $page->through(fn (stdClass $row) => $this->history->formatTotals($row) + $this->technicianData($profiles[$row->technician_id]));

        return response()->json($this->result($page));
    }

    public function vehicle(Request $request, string $vehicle): JsonResponse
    {
        $filters = $this->filters($request);
        $record = Vehicle::withTrashed()->with(['model.brand', 'customer' => fn ($customer) => $customer->withTrashed()])->findOrFail($vehicle);

        return $this->detail($this->history->rows($filters, vehicle: $record->id), $filters, [
            'id' => $record->id,
            'license_plate' => $record->license_plate,
            'vin' => $record->vin,
            'brand' => $record->model?->brand?->name,
            'model' => $record->model?->name,
            'customer_name' => $record->customer?->full_name,
            'is_deleted' => $record->trashed(),
        ]);
    }

    public function technician(Request $request, string $technician): JsonResponse
    {
        $filters = $this->filters($request);
        $record = TechnicianProfile::query()->with(['employee:id,full_name,status', 'specialties:id,name,is_active'])->findOrFail($technician);

        return $this->detail($this->history->rows($filters, technician: $record->id), $filters, $this->technicianData($record));
    }

    public function summary(Request $request): JsonResponse
    {
        $filters = $this->filters($request);

        return response()->json(['data' => $this->history->formatTotals($this->history->totals($this->history->rows($filters))->first())]);
    }

    public function options(): JsonResponse
    {
        return response()->json([
            'technicians' => TechnicianProfile::query()->join('employees', 'employees.id', '=', 'technician_profiles.employee_id')
                ->orderBy('employees.full_name')->orderBy('technician_profiles.id')
                ->get(['technician_profiles.id', 'employees.full_name as name']),
            'services' => Service::query()->orderBy('name')->orderBy('id')->get(['id', 'name']),
        ]);
    }

    public function events(Request $request, string $assignment): JsonResponse
    {
        $filters = $request->validate($this->pageRules());
        $record = WorkItemAssignment::query()->findOrFail($assignment);
        $page = $this->page(DB::table('work_item_assignment_events')->where('assignment_id', $record->id)
            ->orderByDesc('occurred_at')->orderByDesc('id'), $filters)
            ->through(fn (stdClass $row) => $this->eventData($row));

        return response()->json($this->result($page));
    }

    private function eventData(stdClass $row): array
    {
        $event = (new WorkItemAssignmentEvent)->newFromBuilder((array) $row);

        return [
            'id' => $event->id,
            'assignment_id' => $event->assignment_id,
            'actor_id' => $event->actor_id,
            'event_type' => $event->event_type,
            'occurred_at' => $event->occurred_at?->toISOString(),
            'reason' => $event->reason,
            'old_values' => $event->old_values,
            'new_values' => $event->new_values,
        ];
    }

    private function detail(Builder $rows, array $filters, array $entity): JsonResponse
    {
        $summary = $this->history->formatTotals($this->history->totals(clone $rows)->first());
        $number = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['per_page'] ?? 15);
        $ordered = $rows->orderByDesc('reference_at')->orderByDesc('work_item_id')->orderByDesc('assignment_id');
        $pageRows = DB::query()->fromSub($ordered->forPage($number, $size), 'page_rows')->select('page_rows.*')
            ->orderByDesc('reference_at')->orderByDesc('work_item_id')->orderByDesc('assignment_id');
        if (trim($filters['search'] ?? '') === '' && ($filters['source'] ?? null) !== 'LEGACY') {
            $pageRows->selectSub(DB::table('work_item_assignment_events')->select('new_values')
                ->whereColumn('assignment_id', 'page_rows.assignment_id')->where('event_type', 'ASSIGNED')->orderBy('id')->limit(1), 'page_snapshot');
        }
        $page = new LengthAwarePaginator($pageRows->get(), $summary['records'], $size, $number);
        $page->through(fn (stdClass $row) => $this->history->detail($row));

        return response()->json(['entity' => $entity, 'summary' => $summary] + $this->result($page));
    }

    private function technicianData(TechnicianProfile $record): array
    {
        return [
            'id' => $record->id,
            'employee_id' => $record->employee_id,
            'name' => $record->employee?->full_name,
            'employee_status' => $record->employee?->status,
            'level' => $record->level,
            'experience_years' => $record->experience_years,
            'specialties' => $record->specialties->map->only(['id', 'name', 'is_active'])->values(),
        ];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            ...$this->pageRules(),
            'search' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-02', 'before_or_equal:9999-12-30'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:1000-01-02', 'before_or_equal:9999-12-30', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
            'technician_id' => ['nullable', 'integer', 'min:1', 'exists:technician_profiles,id'],
            'service_id' => ['nullable', 'integer', 'min:1', 'exists:services,id'],
            'role' => ['nullable', 'string', Rule::in(['LEAD', 'ASSISTANT'])],
            'status' => ['nullable', 'string', Rule::in(['ASSIGNED', 'IN_PROGRESS', 'COMPLETED', 'CANCELLED', 'REPLACED', 'RELEASED'])],
            'participation' => ['nullable', 'string', Rule::in(['STARTED', 'NOT_STARTED'])],
            'source' => ['nullable', 'string', Rule::in(['SYSTEM', 'LEGACY'])],
        ]);
    }

    private function pageRules(): array
    {
        return [
            'page' => ['sometimes', 'required', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ];
    }

    private function groupPage(Builder $query, array $filters, string $column): LengthAwarePaginator
    {
        $page = (int) ($filters['page'] ?? 1);
        $size = (int) ($filters['per_page'] ?? 15);
        $rows = $query->selectRaw('COUNT(*) OVER () as matched_groups')->forPage($page, $size)->get();
        $total = $rows->first()?->matched_groups ?? ($page === 1 ? 0
            : DB::query()->fromSub($this->history->rows($filters, metrics: false), 'matching')->distinct()->count($column));

        return new LengthAwarePaginator($rows, (int) $total, $size, $page);
    }

    private function page(Builder $query, array $filters): LengthAwarePaginator
    {
        return $query->paginate($filters['per_page'] ?? 15, page: $filters['page'] ?? 1);
    }

    private function result(LengthAwarePaginator $page): array
    {
        return [
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total(),
            ],
        ];
    }
}
