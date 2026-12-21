<?php

namespace App\Services;

use App\Exceptions\InvalidStatusTransitionException;
use App\Models\Account;
use App\Models\Employee;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\TechnicianProfile;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment as Staffing;
use App\Support\GarageDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class WorkItemAssignmentService
{
    public function __construct(private readonly TechnicianMatchingService $matching) {}

    public function assertAssignable(RepairOrder $order, WorkItem $item): void
    {
        abort_unless(in_array($order->status, [RepairOrder::IN_PROGRESS, RepairOrder::WAITING_FOR_PARTS], true)
            && in_array($item->status, [WorkItem::PENDING, WorkItem::IN_PROGRESS], true), 409, 'Hạng mục hiện không thể phân công.');
    }

    public function replacement(WorkItem $item, int $id): Staffing
    {
        return $item->staffAssignments()->findOrFail($id);
    }

    public function save(WorkItem $item, Account $actor, array $data, CarbonImmutable $start, CarbonImmutable $end): Staffing
    {
        $previous = isset($data['replace_id']) ? $this->replacement($item, $data['replace_id']) : null;

        return DB::transaction(function () use ($item, $actor, $data, $start, $end, $previous): Staffing {
            [$order, $item] = $this->lockWork($item);
            $this->assertAssignable($order, $item);
            $this->lockService($item);
            $technician = $this->lockTechnicians(array_filter([$data['technician_id'], $previous?->technician_id]))
                ->firstWhere('id', (int) $data['technician_id']);
            abort_if($technician === null, 422, 'Không tìm thấy kỹ thuật viên.');

            $active = $item->staffAssignments()->active()->orderBy('id')->lockForUpdate()->get();
            if ($previous) {
                $previous = $active->find($previous->id);
                abort_unless($previous && $previous->role === $data['role'], 409, 'Phân công đã thay đổi. Vui lòng tải lại.');
            }
            $lead = $active->firstWhere('role', Staffing::LEAD);
            $role = $data['role'];
            abort_if($role === Staffing::LEAD && $lead && $lead->id !== $previous?->id, 409, 'Hạng mục đã có thợ chính.');
            abort_if($role === Staffing::ASSISTANT && ! $lead, 409, 'Cần chỉ định thợ chính trước khi thêm thợ hỗ trợ.');

            $result = $this->matching->evaluate($item, $role, $start, $end, $previous?->id, new Collection([$technician]));
            abort_if($result['eligible'] === [], 409, implode(' ', $result['excluded'][0]['reasons'] ?? $result['warnings']));

            if ($previous) {
                $this->transition($previous, Staffing::REPLACED, 'REPLACED', $actor, $data['note']);
            }
            $assignment = $item->staffAssignments()->create([
                'technician_id' => $technician->id,
                'role' => $role,
                'status' => Staffing::ASSIGNED,
                'planned_start' => $start,
                'planned_end' => $end,
                'assigned_by' => $actor->id,
                'assigned_at' => now(),
                'note' => $data['note'] ?? null,
            ]);
            $assignment->setRelation('workItem', $item)->setRelation('technician', $technician);
            $legacy = $role === Staffing::LEAD && $item->technician_id !== null && $previous === null
                && ! $item->staffAssignments()->whereKeyNot($assignment->id)->exists()
                ? ['legacy_technician_id' => $item->technician_id, 'legacy_technician_name' => $item->technician?->employee?->full_name]
                : null;
            $this->event($assignment, 'ASSIGNED', $actor, $legacy, $data['note'] ?? null);
            if ($role === Staffing::LEAD) {
                $item->update(['technician_id' => $technician->id]);
            }

            return $assignment;
        }, 3);
    }

    public function cancel(WorkItem $item, Staffing $assignment, Account $actor, string $reason): Staffing
    {
        return DB::transaction(function () use ($item, $assignment, $actor, $reason): Staffing {
            [$order, $item] = $this->lockWork($item);
            $this->assertAssignable($order, $item);
            $this->lockTechnicians([$assignment->technician_id]);
            $assignment = $item->staffAssignments()->active()->lockForUpdate()->find($assignment->id);
            abort_if($assignment === null, 409, 'Phân công đã thay đổi.');
            $this->transition($assignment, Staffing::CANCELLED, 'CANCELLED', $actor, $reason);
            if ($assignment->role === Staffing::LEAD) {
                $item->update(['technician_id' => null]);
            }

            return $assignment;
        }, 3);
    }

    public function participation(WorkItem $item, Staffing $assignment, Account $actor, string $action): Staffing
    {
        return DB::transaction(function () use ($item, $assignment, $actor, $action): Staffing {
            [$order, $item] = $this->lockWork($item);
            $this->assertAssignable($order, $item);
            $this->lockService($item);
            $profiles = $this->lockTechnicians([$assignment->technician_id]);
            $assignment = $item->staffAssignments()->active()->lockForUpdate()->find($assignment->id);
            abort_if($assignment === null || $item->status !== WorkItem::IN_PROGRESS, 409, 'Hạng mục hoặc phân công không còn đang xử lý.');
            if ($action === 'start' && $assignment->status === Staffing::IN_PROGRESS) {
                return $assignment;
            }
            if ($action === 'start') {
                abort_if($assignment->role === Staffing::ASSISTANT && ! $item->staffAssignments()->where('role', Staffing::LEAD)
                    ->where('status', Staffing::IN_PROGRESS)->exists(), 409, 'Thợ chính hiện tại chưa bắt đầu.');
                abort_unless($order->status === RepairOrder::IN_PROGRESS, 409, 'Phiếu chưa sẵn sàng để bắt đầu công việc.');
                $this->begin($item, $assignment, $profiles->find($assignment->technician_id), $actor);
            } else {
                abort_unless($assignment->started_at !== null && $assignment->role === Staffing::ASSISTANT, 409, 'Chỉ kết thúc riêng thợ hỗ trợ đã bắt đầu. Thợ chính kết thúc qua trạng thái hạng mục.');
                $this->transition($assignment, Staffing::COMPLETED, 'COMPLETED', $actor);
            }

            return $assignment;
        }, 3);
    }

    public function changeWorkStatus(WorkItem $item, string $status, ?Account $actor, ?int $expectedLead): WorkItem
    {
        return DB::transaction(function () use ($item, $status, $actor, $expectedLead): WorkItem {
            [$order, $item] = $this->lockWork($item);
            if ($actor) {
                Gate::forUser($actor)->authorize('update', $item);
            }
            if (! in_array($order->status, [RepairOrder::IN_PROGRESS, RepairOrder::WAITING_FOR_PARTS], true)) {
                throw InvalidStatusTransitionException::because('Chỉ cập nhật công việc khi phiếu đang sửa chữa hoặc chờ phụ tùng.');
            }
            if ($item->staffAssignments()->exists()) {
                if ($status === $item->status) {
                    return $item;
                }
                $this->assertAssignable($order, $item);
                abort_unless(match ($item->status) {
                    WorkItem::PENDING => in_array($status, [WorkItem::IN_PROGRESS, WorkItem::CANCELLED], true),
                    WorkItem::IN_PROGRESS => in_array($status, [WorkItem::COMPLETED, WorkItem::CANCELLED], true),
                    default => false,
                }, 409, 'Chuyển trạng thái hạng mục không hợp lệ.');
                $ids = $item->staffAssignments()->active()->pluck('technician_id')->all();
                if ($status === WorkItem::IN_PROGRESS) {
                    $this->lockService($item);
                }
                $profiles = $this->lockTechnicians($ids);
                $assignments = $item->staffAssignments()->active()->orderBy('id')->lockForUpdate()->get();
                $lead = $assignments->firstWhere('role', Staffing::LEAD);
                abort_if($status !== WorkItem::CANCELLED && $lead?->id !== $expectedLead, 409, 'Thợ chính đã thay đổi. Hãy tải lại hạng mục.');
                if ($status === WorkItem::IN_PROGRESS) {
                    abort_if(! $lead || $order->status !== RepairOrder::IN_PROGRESS, 409, 'Cần thợ chính và phiếu đang sửa để bắt đầu hạng mục.');
                    $this->begin($item, $lead, $profiles->find($lead->technician_id), $actor);
                } else {
                    abort_if($status === WorkItem::COMPLETED && $lead?->status !== Staffing::IN_PROGRESS, 409, 'Thợ chính hiện tại phải xác nhận bắt đầu trước khi hoàn tất.');
                    $this->finishAssignments($assignments, $status === WorkItem::CANCELLED, $actor);
                    if ($status === WorkItem::CANCELLED || $lead?->started_at === null) {
                        $item->technician_id = null;
                    }
                }
            }
            $item->status = $status;
            if ($status === WorkItem::IN_PROGRESS) {
                $item->started_at ??= now();
            }
            $item->completed_at = $status === WorkItem::COMPLETED ? now() : null;
            $item->save();

            return $item;
        }, 3);
    }

    /** The caller holds the repair order lock in its closing transaction. */
    public function closeOrder(RepairOrder $order, ?Account $actor, string $reason): void
    {
        $items = $order->workItems()->has('staffAssignments')->whereIn('status', [WorkItem::PENDING, WorkItem::IN_PROGRESS])
            ->orderBy('id')->lockForUpdate()->get();
        $active = Staffing::query()->active()->whereIn('work_item_id', $items->modelKeys());
        $this->lockTechnicians((clone $active)->pluck('technician_id')->all());
        $this->finishAssignments($active->orderBy('id')->lockForUpdate()->get(), true, $actor, $reason);
        foreach ($items as $item) {
            $item->update(['status' => WorkItem::CANCELLED, 'technician_id' => null]);
        }
    }

    private function lockWork(WorkItem $item): array
    {
        return [
            RepairOrder::query()->lockForUpdate()->findOrFail($item->repair_order_id),
            WorkItem::query()->lockForUpdate()->findOrFail($item->id),
        ];
    }

    private function lockTechnicians(array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }
        // Staff and schedule edits use the same employee row before writing technician state.
        $employees = Employee::query()->whereHas('technicianProfile', fn (Builder $query) => $query->whereKey($ids))
            ->orderBy('employees.id')->lockForUpdate()->get()->keyBy('id');
        $accounts = Account::query()->whereKey($employees->pluck('account_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $profiles = TechnicianProfile::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();
        foreach ($profiles as $profile) {
            $employee = $employees[$profile->employee_id];
            $profile->setRelation('employee', $employee->setRelation('account', $accounts->get($employee->account_id)));
        }

        return $profiles;
    }

    private function lockService(WorkItem $item): void
    {
        $item->setRelation('service', $item->service_id === null ? null : Service::query()->lockForUpdate()->find($item->service_id));
    }

    private function begin(WorkItem $item, Staffing $assignment, ?TechnicianProfile $profile, ?Account $actor): void
    {
        if ($assignment->status === Staffing::IN_PROGRESS) {
            return;
        }
        $now = now()->toImmutable()->utc();
        $local = $now->setTimezone(GarageDay::TIMEZONE);
        abort_if($profile === null || $now >= $assignment->planned_end
            || ! $local->isSameDay($assignment->planned_end->setTimezone(GarageDay::TIMEZONE)), 409, 'Khung đã đặt không còn phù hợp. Hãy đổi ca trước khi bắt đầu.');
        $result = $this->matching->evaluate($item, $assignment->role, $now, $assignment->planned_end, $assignment->id, new Collection([$profile]));
        abort_if($result['eligible'] === [], 409, implode(' ', $result['excluded'][0]['reasons'] ?? $result['warnings']));
        $conflict = Staffing::query()->active()->where('technician_id', $assignment->technician_id)
            ->whereKeyNot($assignment->id)
            ->where(fn (Builder $query) => $query->where('status', Staffing::IN_PROGRESS)
                ->orWhere(fn (Builder $query) => $query->where('planned_start', '<', $assignment->planned_end)
                    ->where('planned_end', '>', $now)))
            ->orderBy('id')->lockForUpdate()->first();
        abort_if($conflict !== null, 409, 'Thời gian thực tế xung đột với một hạng mục khác.');
        $this->transition($assignment, Staffing::IN_PROGRESS, 'STARTED', $actor);
    }

    private function finishAssignments(Collection $assignments, bool $cancelled, ?Account $actor, ?string $reason = null): void
    {
        foreach ($assignments as $assignment) {
            $status = match (true) {
                $cancelled => Staffing::CANCELLED,
                $assignment->role === Staffing::LEAD && $assignment->started_at !== null => Staffing::COMPLETED,
                default => Staffing::RELEASED,
            };
            $this->transition($assignment, $status, $status, $actor, $reason);
        }
    }

    private function snapshot(Staffing $assignment): array
    {
        return $assignment->only(['technician_id', 'role', 'status', 'planned_start', 'planned_end', 'started_at', 'ended_at']);
    }

    private function transition(Staffing $assignment, string $status, string $event, ?Account $actor, ?string $reason = null): void
    {
        $before = $this->snapshot($assignment);
        $assignment->status = $status;
        if ($status === Staffing::IN_PROGRESS) {
            $assignment->started_at = now();
        } elseif ($assignment->started_at !== null) {
            $assignment->ended_at = now();
        }
        $assignment->save();
        $this->event($assignment, $event, $actor, $before, $reason);
    }

    private function event(Staffing $assignment, string $type, ?Account $actor, ?array $before, ?string $reason): void
    {
        $assignment->events()->create([
            'actor_id' => $actor?->id,
            'event_type' => $type,
            'occurred_at' => now(),
            'old_values' => $before,
            'new_values' => $this->snapshot($assignment) + ($type === 'ASSIGNED' ? [
                'technician_name' => $assignment->technician?->employee?->full_name,
                'service_id' => $assignment->workItem?->service_id,
                'service_name' => $assignment->workItem?->service?->name,
                'work_item_description' => $assignment->workItem?->description,
            ] : []),
            'reason' => $reason,
        ]);
    }
}
