<?php

namespace App\Services;

use App\Models\Holiday;
use App\Models\TechnicianProfile;
use App\Models\TechnicianSchedule;
use App\Models\WorkingHour;
use Carbon\CarbonImmutable;

class TechnicianScheduleService
{
    public function days(TechnicianProfile $technician, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $hours = WorkingHour::query()->get()->keyBy('day_of_week');
        $holidays = Holiday::query()->where('holiday_date', '>=', $from->toDateString())
            ->where('holiday_date', '<', $to->addDay()->toDateString())
            ->get()->keyBy(fn (Holiday $holiday) => $holiday->holiday_date->toDateString());
        $schedules = $technician->schedules()->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->get()->keyBy('work_date');
        $days = [];

        for ($date = $from; $date <= $to; $date = $date->addDay()) {
            $day = $date->toDateString();
            $days[] = $this->day($technician->id, $day, $hours->get($date->dayOfWeek), $holidays->get($day), $schedules->get($day));
        }

        return $days;
    }

    public function forTechnicians(array $technicianIds, CarbonImmutable $date, bool $lock): array
    {
        $day = $date->toDateString();
        $hours = WorkingHour::query()->where('day_of_week', $date->dayOfWeek)->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $holiday = Holiday::query()->where('holiday_date', '>=', $day)
            ->where('holiday_date', '<', $date->addDay()->toDateString())->when($lock, fn ($query) => $query->lockForUpdate())->first();
        $schedules = TechnicianSchedule::query()->where('work_date', $day)
            ->whereIn('technician_id', $technicianIds)->orderBy('technician_id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('technician_id');
        $windows = [];
        foreach ($technicianIds as $id) {
            $windows[$id] = $this->day($id, $day, $hours, $holiday, $schedules->get($id));
        }

        return $windows;
    }

    private function day(int $technicianId, string $day, ?WorkingHour $hoursForDay, ?Holiday $holiday, ?TechnicianSchedule $schedule): array
    {
        $open = $hoursForDay?->is_active && ! $holiday && $hoursForDay->open_time < $hoursForDay->close_time;
        $start = $open ? substr($hoursForDay->open_time, 0, 5) : null;
        $end = $open ? substr($hoursForDay->close_time, 0, 5) : null;
        $customStart = $schedule?->shift_start === null ? null : substr($schedule->shift_start, 0, 5);
        $customEnd = $schedule?->shift_end === null ? null : substr($schedule->shift_end, 0, 5);
        $effectiveStart = $open && ! $schedule?->is_off ? max($start, $customStart ?? $start) : null;
        $effectiveEnd = $open && ! $schedule?->is_off ? min($end, $customEnd ?? $end) : null;
        $hasShift = $effectiveStart !== null && $effectiveEnd !== null && $effectiveStart < $effectiveEnd;

        return [
            'date' => $day,
            'garage_start' => $start,
            'garage_end' => $end,
            'garage_holiday' => $holiday !== null,
            'holiday_reason' => $holiday?->reason,
            'mode' => $schedule?->is_off ? 'OFF' : ($customStart !== null || $customEnd !== null ? 'SHIFT' : 'DEFAULT'),
            'shift_start' => $customStart,
            'shift_end' => $customEnd,
            'effective_start' => $hasShift ? $effectiveStart : null,
            'effective_end' => $hasShift ? $effectiveEnd : null,
            'note' => $schedule?->note,
            'revision' => hash('sha256', serialize([
                $technicianId, $day, $schedule?->id, $customStart, $customEnd, $schedule?->is_off, $schedule?->note,
            ])),
        ];
    }
}
