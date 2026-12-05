<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Specialty;
use App\Models\TechnicianProfile;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment;
use App\Support\GarageDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class TechnicianMatchingService
{
    public function __construct(private readonly TechnicianScheduleService $calendar) {}

    public function evaluate(WorkItem $item, string $role, CarbonImmutable $start, CarbonImmutable $end, ?int $ignore = null, ?Collection $candidates = null): array
    {
        $locking = $candidates !== null;
        $candidates ??= TechnicianProfile::query()->with(['employee.account', 'specialties'])->orderBy('id')->get();
        $ids = $candidates->modelKeys();
        $service = $item->service;
        $required = $service?->specialtyRequirements()->orderBy('specialties.id')
            ->when($locking, fn ($query) => $query->lockForUpdate())->get() ?? new Collection;
        $levels = $locking && $required->isNotEmpty()
            ? DB::table('specialty_technician_profile')->whereIn('technician_profile_id', $ids)
                ->whereIn('specialty_id', $required->modelKeys())->orderBy('specialty_id')->lockForUpdate()
                ->get()->groupBy('technician_profile_id')
            : collect();

        $configured = (bool) $service?->specialty_requirements_configured;
        $inactive = $required->contains(fn (Specialty $specialty) => ! $specialty->is_active);
        $warnings = [];
        if (! $configured) {
            $warnings[] = 'Dịch vụ chưa cấu hình yêu cầu chuyên môn. Thợ chính chưa thể được xác minh.';
        }
        if ($inactive) {
            $warnings[] = 'Dịch vụ yêu cầu chuyên môn đã ngừng sử dụng. Cần cập nhật cấu hình trước khi phân công.';
        }

        $local = $start->setTimezone(GarageDay::TIMEZONE);
        $dayStart = $local->startOfDay()->utc();
        $dayEnd = $local->startOfDay()->addDay()->utc();
        $windows = $this->calendar->forTechnicians($ids, $local, $locking);
        $now = now()->toImmutable()->utc();
        $busy = WorkItemAssignment::query()->active()->whereIn('technician_id', $ids)
            ->when($ignore !== null, fn (Builder $query) => $query->whereKeyNot($ignore))
            ->where(fn (Builder $query) => $query->where('work_item_id', $item->id)
                ->orWhere(fn (Builder $query) => $query->where('planned_end', '>', $dayStart)
                    ->where(fn (Builder $query) => $query->where('planned_start', '<', $dayEnd)->orWhere('started_at', '<', $dayEnd)))
                ->orWhere(fn (Builder $query) => $query->where('status', WorkItemAssignment::IN_PROGRESS)->where('planned_end', '<=', $now)))
            ->orderBy('id')->when($locking, fn ($query) => $query->lockForUpdate())->get()->groupBy('technician_id');

        $eligible = [];
        $excluded = [];
        foreach ($candidates as $profile) {
            $window = $windows[$profile->id];
            $reasons = [];
            $employee = $profile->employee;
            if ($employee?->account?->role !== Account::ROLE_TECHNICIAN) {
                $reasons[] = 'Tài khoản không có vai trò kỹ thuật viên.';
            }
            if ($employee?->status !== 'ACTIVE' || ! $employee?->account?->isActive()) {
                $reasons[] = 'Tài khoản hoặc hồ sơ nhân viên không hoạt động.';
            }
            if (! $profile->is_available) {
                $reasons[] = 'Kỹ thuật viên chưa sẵn sàng.';
            }
            if ($inactive || (! $configured && $role === WorkItemAssignment::LEAD)) {
                $reasons = [...$reasons, ...$warnings];
            }

            $skills = [];
            if ($role === WorkItemAssignment::LEAD) {
                foreach ($required as $requirement) {
                    $skill = $locking
                        ? $levels->get($profile->id)?->firstWhere('specialty_id', $requirement->id)
                        : $profile->specialties->firstWhere('id', $requirement->id)?->pivot;
                    $level = $this->level($skill?->level ?? $profile->level);
                    if ($skill === null || ! $requirement->is_active || $level < $this->level($requirement->pivot->minimum_level)) {
                        $reasons[] = 'Thiếu chuyên môn hoặc tay nghề tối thiểu: '.$requirement->name.'.';
                    } else {
                        $skills[] = $level;
                    }
                }
            }

            $localStart = $local->format('H:i');
            $localEnd = $end->setTimezone(GarageDay::TIMEZONE)->format('H:i');
            if (! $window['effective_start'] || $localStart < $window['effective_start'] || $localEnd > $window['effective_end']) {
                $reasons[] = $window['garage_holiday'] || $window['mode'] === 'OFF'
                    ? 'Gara hoặc kỹ thuật viên nghỉ.'
                    : 'Khoảng giờ nằm ngoài ca làm hiệu lực.';
            }

            $minutes = 0;
            foreach ($busy->get($profile->id, []) as $reservation) {
                $reservedStart = $reservation->started_at === null ? $reservation->planned_start : min($reservation->planned_start, $reservation->started_at);
                if ((int) $reservation->work_item_id === (int) $item->id) {
                    $reasons[] = 'Kỹ thuật viên đã được phân công vào hạng mục này.';
                } elseif ($reservation->status === WorkItemAssignment::IN_PROGRESS && $reservation->planned_end <= $now && $end > $now) {
                    $reasons[] = 'Có công việc đang kéo dài quá giờ và chưa kết thúc.';
                } elseif ($reservedStart < $end && $reservation->planned_end > $start) {
                    $reasons[] = 'Trùng giờ với hạng mục đã được phân công.';
                }
                $minutes += max(0, (min($reservation->planned_end->timestamp, $dayEnd->timestamp)
                    - max($reservedStart->timestamp, $dayStart->timestamp)) / 60);
            }

            $row = [
                'technician_id' => $profile->id,
                'name' => $employee?->full_name,
                'level' => $profile->level,
                'experience_years' => $profile->experience_years,
                'workload_minutes' => (int) $minutes,
                'shift' => ['start' => $window['effective_start'], 'end' => $window['effective_end']],
            ];
            if ($reasons !== []) {
                $excluded[] = [...$row, 'reasons' => array_values(array_unique($reasons))];

                continue;
            }

            $shiftStart = CarbonImmutable::parse($local->toDateString().' '.$window['effective_start'], GarageDay::TIMEZONE);
            $shiftEnd = CarbonImmutable::parse($local->toDateString().' '.$window['effective_end'], GarageDay::TIMEZONE);
            $capacity = ($shiftEnd->timestamp - $shiftStart->timestamp) / 60;
            $components = [
                'skill' => round(45 * ($skills === [] ? $this->level($profile->level) : array_sum($skills) / count($skills)) / 3, 2),
                'workload' => round(35 * (1 - min(1, $minutes / $capacity)), 2),
                'experience' => $profile->experience_years === null ? 0 : round(20 * max(0, min(10, $profile->experience_years)) / 10, 2),
            ];
            $eligible[] = [
                ...$row,
                'score' => round(array_sum($components), 2),
                'components' => $components,
                'reasons' => [
                    $role === WorkItemAssignment::ASSISTANT ? 'Đủ điều kiện hỗ trợ trong ca.' : 'Đạt yêu cầu tay nghề, còn ca và không trùng giờ.',
                    $profile->experience_years === null ? 'Kinh nghiệm chưa được xác minh.' : 'Kinh nghiệm đã khai báo: '.$profile->experience_years.' năm.',
                ],
            ];
        }

        usort($eligible, fn (array $a, array $b) => ($b['score'] <=> $a['score'])
            ?: ($a['workload_minutes'] <=> $b['workload_minutes']) ?: ($a['technician_id'] <=> $b['technician_id']));

        return [
            'planned_start' => $start->toIso8601String(),
            'planned_end' => $end->toIso8601String(),
            'warnings' => $warnings,
            'eligible' => $eligible,
            'excluded' => $excluded,
        ];
    }

    private function level(?string $level): int
    {
        return match ($level) {
            'EXPERT' => 3,
            'SENIOR' => 2,
            'JUNIOR' => 1,
            default => 0,
        };
    }
}
