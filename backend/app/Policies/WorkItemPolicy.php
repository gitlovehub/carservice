<?php

namespace App\Policies;

use App\Models\Account;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment;

class WorkItemPolicy
{
    public function view(Account $account, WorkItem $workItem): bool
    {
        return $this->canManageAll($account)
            || ($account->hasRole(Account::ROLE_TECHNICIAN) && $account->employee
                && WorkItem::query()->whereKey($workItem->id)->forTechnician($account->employee->id)->exists())
            || ($account->customer && (int) $workItem->repairOrder?->customer_id === (int) $account->customer->id);
    }

    public function update(Account $account, WorkItem $workItem): bool
    {
        if ($workItem->staffAssignments()->exists() && $this->canManageAll($account)) {
            return $this->manageAssignments($account, $workItem);
        }

        return $this->canManageAll($account) || $this->isAssignedTechnician($account, $workItem);
    }

    public function recordParts(Account $account, WorkItem $workItem): bool
    {
        if (! $workItem->staffAssignments()->exists()) {
            return $this->update($account, $workItem);
        }

        return $this->manageAssignments($account, $workItem) || ($account->hasRole(Account::ROLE_TECHNICIAN)
            && $account->employee && $workItem->staffAssignments()->where('status', WorkItemAssignment::IN_PROGRESS)
                ->whereHas('technician', fn ($query) => $query->where('employee_id', $account->employee->id))->exists());
    }

    public function manageAssignments(Account $account, WorkItem $workItem): bool
    {
        return $this->canManageAll($account)
            && $workItem->repairOrder !== null
            && ($account->hasRole(Account::ROLE_ADMIN) || ($account->employee !== null
                && $account->employee->id === $workItem->repairOrder->advisor_id));
    }

    private function canManageAll(Account $account): bool
    {
        return $account->hasRole(Account::ROLE_ADVISOR)
            || $account->hasRole(Account::ROLE_ADMIN);
    }

    private function isAssignedTechnician(Account $account, WorkItem $workItem): bool
    {
        $employeeId = $account->employee?->id;

        if (! $account->hasRole(Account::ROLE_TECHNICIAN) || $employeeId === null) {
            return false;
        }
        if ($workItem->staffAssignments()->exists()) {
            return $workItem->staffAssignments()->active()->where('role', WorkItemAssignment::LEAD)
                ->whereHas('technician', fn ($query) => $query->where('employee_id', $employeeId))->exists();
        }

        return
                (int) $workItem->technician?->employee_id === (int) $employeeId
                || $workItem->repairOrder?->assignments()
                    ->whereHas('technician', fn ($query) => $query->where('employee_id', $employeeId))
                    ->exists();
    }
}
