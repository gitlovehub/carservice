<?php

namespace App\Http\Requests;

use App\Models\WorkItemAssignment;
use App\Support\GarageDay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WorkItemAssignmentRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in([WorkItemAssignment::LEAD, WorkItemAssignment::ASSISTANT])],
            'planned_start' => ['required', 'date_format:Y-m-d\TH:i'],
            'planned_end' => ['nullable', 'date_format:Y-m-d\TH:i', 'after:planned_start'],
            'technician_id' => [$this->isMethod('GET') ? 'prohibited' : 'required', 'integer', 'min:1'],
            'replace_id' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:500', ...($this->isMethod('GET') ? [] : ['required_with:replace_id'])],
        ];
    }

    public function window(?int $standardMinutes): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $this->validated('planned_start'), GarageDay::TIMEZONE);
        $input = $this->validated('planned_end');
        $end = $input !== null
            ? CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $input, GarageDay::TIMEZONE)
            : ($standardMinutes > 0 ? $start->addMinutes($standardMinutes) : null);
        if ($end === null || ! $start->isSameDay($end) || $end <= $start) {
            throw ValidationException::withMessages(['planned_end' => 'Nhập giờ kết thúc sau giờ bắt đầu, trong cùng ngày làm việc của gara.']);
        }

        return [$start->utc(), $end->utc()];
    }
}
