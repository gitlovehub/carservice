<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\RepairOrder;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment;
use App\Services\RepairOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
<<<<<<< HEAD
use Illuminate\Validation\Rule;
=======
use Illuminate\Support\Facades\DB;
>>>>>>> 9cf1a1c00b3835dc8e14e26ba630e759a658e587

class WorkItemController extends Controller
{
    public function __construct(private readonly RepairOrderService $service) {}

    public function index(Request $request, RepairOrder $repairOrder): JsonResponse
    {
        $items = $repairOrder->workItems()->with(['technician.employee', 'usedParts.part']);
        if ($request->user()->role === Account::ROLE_TECHNICIAN) {
            $items->forTechnician($request->user()->employee?->id ?? 0);
            if (! (clone $items)->exists()) {
                $this->authorize('view', $repairOrder);
            }
        } else {
            $this->authorize('view', $repairOrder);
        }

        return response()->json($items->get());
    }

    public function updateStatus(Request $request, WorkItem $workItem): JsonResponse
    {
        $this->authorize('update', $workItem);

        $data = $request->validate([
            'status' => ['required', 'string', 'in:PENDING,IN_PROGRESS,COMPLETED,CANCELLED'],
            'lead_assignment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $lead = array_key_exists('lead_assignment_id', $data) ? $data['lead_assignment_id']
            : $workItem->staffAssignments()->active()->where('role', WorkItemAssignment::LEAD)->value('id');
        $item = $this->service->updateWorkItemStatus($workItem, $data['status'], $request->user(), $lead);

        return response()->json($item);
    }

    public function storeUsedPart(Request $request, RepairOrder $repairOrder): JsonResponse
    {

        // Đơn giá luôn theo báo giá khách đã duyệt (RepairOrderService::recordUsedPart) — không nhận giá từ client.
        $data = $request->validate([
<<<<<<< HEAD
            'work_item_id' => ['nullable', 'integer', Rule::exists('work_items', 'id')->where('repair_order_id', $repairOrder->id)],
=======
            'work_item_id' => ['nullable', 'integer', 'min:1'],
>>>>>>> 9cf1a1c00b3835dc8e14e26ba630e759a658e587
            'part_id' => ['required', 'integer', 'exists:parts,id'],
            'quantity' => ['required', 'integer', 'min:1'],
        ], ['work_item_id.exists' => 'Công việc không thuộc phiếu sửa chữa này.']);

        $usedPart = DB::transaction(function () use ($request, $repairOrder, $data) {
            $order = RepairOrder::query()->lockForUpdate()->findOrFail($repairOrder->id);
            $item = isset($data['work_item_id']) ? $order->workItems()->lockForUpdate()->findOrFail($data['work_item_id']) : null;
            if ($item && $item->staffAssignments()->exists()) {
                $this->authorize('recordParts', $item);
            } else {
                $this->authorize('update', $order);
                if ($item && $request->user()->role === Account::ROLE_TECHNICIAN) {
                    $this->authorize('recordParts', $item);
                }
            }

            return $this->service->recordUsedPart($order, $data);
        }, 3);

        return response()->json($usedPart, 201);
    }
}
