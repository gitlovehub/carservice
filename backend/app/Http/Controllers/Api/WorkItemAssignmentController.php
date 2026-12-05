<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkItemAssignmentRequest;
use App\Models\Account;
use App\Models\RepairOrder;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment as Staffing;
use App\Models\WorkItemAssignmentEvent;
use App\Services\TechnicianMatchingService;
use App\Services\WorkItemAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkItemAssignmentController extends Controller
{
    public function __construct(private readonly WorkItemAssignmentService $staffing) {}

    public function index(Request $request, string $workItem): JsonResponse
    {
        $item = WorkItem::query()->with(['repairOrder', 'technician.employee'])->findOrFail($workItem);
        $technician = $request->user()->role === Account::ROLE_TECHNICIAN;
        $this->authorize($technician ? 'view' : 'manageAssignments', $item);
        $query = $item->staffAssignments()->active()->with('technician.employee:id,full_name')->orderBy('id');
        if ($technician) {
            $query->whereHas('technician', fn ($profile) => $profile->where('employee_id', $request->user()->employee?->id));
        }
        $assignments = $query->get();
        $overruns = $assignments->filter(fn (Staffing $row) => $row->status === Staffing::IN_PROGRESS && $row->planned_end <= now());
        $next = $technician || $overruns->isEmpty() ? collect() : Staffing::query()->active()
            ->whereIn('technician_id', $overruns->pluck('technician_id'))->where('work_item_id', '!=', $item->id)
            ->where('status', Staffing::ASSIGNED)->orderBy('planned_start')->orderBy('id')->get()->groupBy('technician_id');

        return response()->json([
            'data' => $assignments->map(fn (Staffing $row) => $this->row($row, $technician) + [
                'overrun' => $overruns->contains('id', $row->id),
                'next_planned_start' => $next->get($row->technician_id)?->first(fn (Staffing $next) => $next->planned_start >= $row->planned_end)?->planned_start?->toIso8601String(),
            ]),
            'legacy_technician' => ! $technician && ! $item->staffAssignments()->exists() ? $item->technician?->employee?->full_name : null,
            'standard_minutes' => $item->standard_minutes,
            'status' => $item->status,
            'can_assign' => ! $technician && in_array($item->status, [WorkItem::PENDING, WorkItem::IN_PROGRESS], true)
                && in_array($item->repairOrder->status, [RepairOrder::IN_PROGRESS, RepairOrder::WAITING_FOR_PARTS], true),
        ]);
    }

    public function candidates(WorkItemAssignmentRequest $request, string $workItem, TechnicianMatchingService $matching): JsonResponse
    {
        $item = $this->managedItem($workItem);
        $this->staffing->assertAssignable($item->repairOrder, $item);
        [$start, $end] = $request->window($item->standard_minutes);
        $replacement = $request->validated('replace_id');
        if ($replacement !== null) {
            $previous = $this->staffing->replacement($item, $replacement);
            abort_unless(in_array($previous->status, Staffing::ACTIVE, true) && $previous->role === $request->validated('role'), 409);
        }

        return response()->json($matching->evaluate($item, $request->validated('role'), $start, $end, $replacement));
    }

    public function store(WorkItemAssignmentRequest $request, string $workItem): JsonResponse
    {
        $item = $this->managedItem($workItem);
        [$start, $end] = $request->window($item->standard_minutes);
        $row = $this->staffing->save($item, $request->user(), $request->validated(), $start, $end);

        return response()->json(['data' => $this->row($row->load('technician.employee:id,full_name'))], 201);
    }

    public function destroy(Request $request, string $workItem, string $assignment): JsonResponse
    {
        $item = $this->managedItem($workItem);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $row = $this->staffing->cancel($item, $this->staffing->replacement($item, (int) $assignment), $request->user(), $data['reason']);

        return response()->json(['data' => $this->row($row->load('technician.employee:id,full_name'))]);
    }

    public function history(Request $request, string $workItem): JsonResponse
    {
        $item = $this->managedItem($workItem);
        $filters = $request->validate(['page' => ['sometimes', 'integer', 'between:1,1000000']]);
        $events = WorkItemAssignmentEvent::query()
            ->whereIn('assignment_id', $item->staffAssignments()->select('id'))
            ->with(['assignment.events' => fn ($events) => $events->where('event_type', 'ASSIGNED')])
            ->orderByDesc('id')->paginate(15, page: $filters['page'] ?? 1)
            ->through(fn (WorkItemAssignmentEvent $event) => [
                ...$event->only(['id', 'assignment_id', 'actor_id', 'event_type', 'occurred_at', 'old_values', 'new_values', 'reason']),
                'technician_name' => $event->assignment->events->first()?->new_values['technician_name'] ?? null,
            ]);

        return response()->json($events);
    }

    public function participation(Request $request, string $workItem, string $assignment): JsonResponse
    {
        $item = WorkItem::query()->findOrFail($workItem);
        $technician = $request->user()->role === Account::ROLE_TECHNICIAN;
        if ($technician) {
            $row = $item->staffAssignments()->active()
                ->whereHas('technician', fn ($profile) => $profile->where('employee_id', $request->user()->employee?->id ?? 0))
                ->findOrFail($assignment);
        } else {
            $this->authorize('manageAssignments', $item);
            $row = $this->staffing->replacement($item, (int) $assignment);
        }
        $data = $request->validate(['action' => ['required', Rule::in(['start', 'finish'])]]);
        $row = $this->staffing->participation($item, $row, $request->user(), $data['action']);

        return response()->json(['data' => $this->row($row->load('technician.employee:id,full_name'), $technician)]);
    }

    private function managedItem(string $id): WorkItem
    {
        $item = WorkItem::query()->with('repairOrder')->findOrFail($id);
        $this->authorize('manageAssignments', $item);

        return $item;
    }

    private function row(Staffing $row, bool $technician = false): array
    {
        return [
            ...$row->only(['id', 'technician_id', 'role', 'status', 'planned_start', 'planned_end', 'assigned_at', 'started_at', 'ended_at']),
            'technician_name' => $row->technician?->employee?->full_name,
            ...($technician ? [] : $row->only(['assigned_by', 'note'])),
        ];
    }
}
