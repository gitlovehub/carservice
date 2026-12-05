<?php

namespace App\Services;

use App\Support\GarageDay;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

class WorkforceHistoryService
{
    public function rows(array $filters, ?int $vehicle = null, ?int $technician = null, bool $metrics = true): Builder
    {
        $new = DB::table('work_item_assignments')->selectRaw(
            "id as assignment_id, work_item_id, technician_id, role, status, planned_start, planned_end,
            assigned_at, started_at, ended_at, 'SYSTEM' as source, NULL as legacy_name"
        );
        $legacy = DB::table('work_items as old')->whereNotNull('old.technician_id')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('work_item_assignments as existing')->whereColumn('existing.work_item_id', 'old.id'))
            ->selectRaw("NULL as assignment_id, old.id as work_item_id, old.technician_id, NULL as role, NULL as status,
                NULL as planned_start, NULL as planned_end, NULL as assigned_at, NULL as started_at, NULL as ended_at, 'LEGACY' as source, NULL as legacy_name");
        $historical = DB::table('work_item_assignment_events as evidence')
            ->join('work_item_assignments as linked', 'linked.id', '=', 'evidence.assignment_id')
            ->where('evidence.event_type', 'ASSIGNED')->whereNotNull('evidence.old_values->legacy_technician_id');
        $grammar = $historical->getGrammar();
        $idType = DB::getDriverName() === 'sqlite' ? 'INTEGER' : 'UNSIGNED';
        $legacyId = 'CAST('.$grammar->wrap('evidence.old_values->legacy_technician_id').' AS '.$idType.')';
        $legacyName = $grammar->wrap('evidence.old_values->legacy_technician_name');
        $historical->selectRaw("NULL as assignment_id, linked.work_item_id, {$legacyId} as technician_id, NULL as role, NULL as status,
            NULL as planned_start, NULL as planned_end, NULL as assigned_at, NULL as started_at, NULL as ended_at, 'LEGACY' as source,
            NULLIF({$legacyName}, 'null') as legacy_name")->distinct();

        $source = match ($filters['source'] ?? null) {
            'SYSTEM' => $new,
            'LEGACY' => $legacy->unionAll($historical),
            default => isset($filters['role']) || isset($filters['status']) || isset($filters['participation'])
                ? $new
                : $new->unionAll($legacy)->unionAll($historical),
        };

        $searching = isset($filters['search']) && trim($filters['search']) !== '';
        $searchSnapshots = $searching && ($filters['source'] ?? null) !== 'LEGACY';

        $rows = DB::query()->fromSub($source, 'log')
            ->join('work_items as item', 'item.id', '=', 'log.work_item_id')
            ->join('repair_orders as ro', 'ro.id', '=', 'item.repair_order_id')
            ->join('vehicles as car', 'car.id', '=', 'ro.vehicle_id')
            ->leftJoin('customers as customer', 'customer.id', '=', 'ro.customer_id')
            ->leftJoin('customers as owner', 'owner.id', '=', 'car.customer_id')
            ->leftJoin('vehicle_models as model', 'model.id', '=', 'car.model_id')
            ->leftJoin('vehicle_brands as brand', 'brand.id', '=', 'model.brand_id')
            ->join('technician_profiles as profile', 'profile.id', '=', 'log.technician_id')
            ->join('employees as employee', 'employee.id', '=', 'profile.employee_id')
            ->leftJoin('services as service', 'service.id', '=', 'item.service_id')
            ->select([
                'log.*', 'ro.id as repair_order_id', 'ro.repair_order_code', 'ro.status as order_status',
                'car.id as vehicle_id', 'car.license_plate', 'car.vin', 'car.deleted_at as vehicle_deleted_at',
                'brand.name as brand', 'model.name as model', 'owner.full_name as customer_name',
                'item.status as item_status', 'item.description as item_description', 'item.service_id',
                'employee.id as employee_id', 'employee.full_name as technician_name', 'employee.status as employee_status',
                'profile.level', 'profile.experience_years', 'service.name as service_name', 'customer.full_name as order_customer_name',
            ])
            ->selectRaw('COALESCE(log.started_at, log.assigned_at, ro.received_at) as reference_at');

        if ($searchSnapshots) {
            $snapshots = DB::table('work_item_assignment_events')->where('event_type', 'ASSIGNED')
                ->selectRaw('assignment_id, MIN(id) as event_id')->groupBy('assignment_id');
            $rows->leftJoinSub($snapshots, 'initial_event', 'initial_event.assignment_id', '=', 'log.assignment_id')
                ->leftJoin('work_item_assignment_events as recorded', 'recorded.id', '=', 'initial_event.event_id')
                ->addSelect('recorded.new_values as snapshot');
        } else {
            $rows->selectRaw('NULL as snapshot');
        }

        foreach (['technician_id' => 'log.technician_id', 'service_id' => 'item.service_id', 'role' => 'log.role', 'status' => 'log.status'] as $filter => $column) {
            if (isset($filters[$filter])) {
                $rows->where($column, $filters[$filter]);
            }
        }
        if ($vehicle !== null) {
            $rows->where('car.id', $vehicle);
        }
        if ($technician !== null) {
            $rows->where('profile.id', $technician);
        }
        if (isset($filters['participation'])) {
            if ($filters['participation'] === 'STARTED') {
                $rows->whereNotNull('log.started_at');
            } else {
                $rows->whereNull('log.started_at')->where('log.source', 'SYSTEM');
            }
        }

        if ($searching) {
            $term = '%'.strtr(trim($filters['search']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $rows->where(function (Builder $q) use ($term, $searchSnapshots): void {
                foreach (['car.license_plate', 'car.vin', 'customer.full_name', 'customer.phone', 'ro.repair_order_code',
                    'owner.full_name', 'owner.phone', 'employee.full_name', 'service.name', 'log.legacy_name'] as $column) {
                    $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$term]);
                }
                if ($searchSnapshots) {
                    foreach (['technician_name', 'service_name'] as $key) {
                        $column = $q->getGrammar()->wrap('recorded.new_values->'.$key);
                        $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$term]);
                    }
                }
            });
        }

        $lower = isset($filters['date_from']) ? GarageDay::start($filters['date_from'])->toDateTimeString() : '1000-01-01 00:00:00';
        $upper = isset($filters['date_to']) ? GarageDay::start($filters['date_to'])->addDay()->toDateTimeString() : '9999-12-31 23:59:59';
        $now = now()->utc()->toDateTimeString();
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            $rows->where(function (Builder $q) use ($lower, $upper, $now): void {
                $q->whereBetween(DB::raw('COALESCE(log.started_at, log.assigned_at, ro.received_at)'), [$lower, $upper])
                    ->whereRaw('COALESCE(log.started_at, log.assigned_at, ro.received_at) < ?', [$upper])
                    ->orWhere(fn (Builder $interval) => $interval->where('log.started_at', '<', $lower)
                        ->whereRaw('COALESCE(log.ended_at, ?) > ?', [$now, $lower]));
            });
        }

        if (! $metrics) {
            return $rows;
        }

        $window = DB::query()->fromSub($rows, 'raw_log')->select('raw_log.*')
            ->selectRaw('CASE WHEN started_at < ? THEN ? ELSE started_at END as clipped_start', [$lower, $lower])
            ->selectRaw('CASE WHEN COALESCE(ended_at, ?) > ? THEN ? ELSE COALESCE(ended_at, ?) END as clipped_end', [$now, $upper, $upper, $now]);
        $seconds = DB::getDriverName() === 'sqlite'
            ? "(CAST(strftime('%s', clipped_end) AS INTEGER) - CAST(strftime('%s', clipped_start) AS INTEGER))"
            : 'TIMESTAMPDIFF(SECOND, clipped_start, clipped_end)';

        $result = DB::query()->fromSub($window, 'period_log')->select('period_log.*')
            ->selectRaw("CASE WHEN ended_at IS NOT NULL AND started_at IS NOT NULL AND ended_at <= ? AND clipped_end >= clipped_start THEN {$seconds} END as actual_seconds", [$now])
            ->selectRaw('CASE WHEN ended_at IS NOT NULL AND (started_at IS NULL OR ended_at < started_at OR ended_at > ?) THEN 1 ELSE 0 END as invalid_interval', [$now]);

        if (($filters['source'] ?? null) === 'LEGACY') {
            return $result->selectRaw('0 as overlaps');
        }

        return $result->leftJoinSub($this->overlapScan($lower, $upper, $now, $technician ?? $filters['technician_id'] ?? null), 'scan', 'scan.id', '=', 'period_log.assignment_id')
            ->selectRaw('CASE WHEN scan.active_at_start > 1 OR scan.next_start < period_log.clipped_end THEN 1 ELSE 0 END as overlaps');
    }

    private function overlapScan(string $lower, string $upper, string $now, ?int $technician): Builder
    {
        // Include otherwise filtered-out assignments so a conflict on another vehicle remains visible.
        $intervals = DB::table('work_item_assignments')->select('id', 'technician_id')
            ->where('started_at', '<', $upper)
            ->whereRaw('COALESCE(ended_at, ?) > ?', [$now, $lower])
            ->whereRaw('COALESCE(ended_at, ?) > started_at', [$now])
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '<=', $now))
            ->selectRaw('CASE WHEN started_at < ? THEN ? ELSE started_at END as window_start', [$lower, $lower])
            ->selectRaw('CASE WHEN COALESCE(ended_at, ?) > ? THEN ? ELSE COALESCE(ended_at, ?) END as window_end', [$now, $upper, $upper, $now]);
        if ($technician !== null) {
            $intervals->where('technician_id', $technician);
        }

        $starts = DB::query()->fromSub(clone $intervals, 'starts')->selectRaw('id, technician_id, window_start as stamp, 1 as delta');
        $ends = DB::query()->fromSub($intervals, 'ends')->selectRaw('id, technician_id, window_end as stamp, -1 as delta');
        // At equal timestamps, close old intervals before starting new ones.
        $sweep = DB::query()->fromSub($starts->unionAll($ends), 'endpoints')->select('endpoints.*')
            ->selectRaw('SUM(delta) OVER (
                PARTITION BY technician_id ORDER BY stamp, delta, id ROWS UNBOUNDED PRECEDING
            ) as active_at_start');

        return DB::query()->fromSub($sweep, 'sweep')->where('delta', 1)->select('id', 'active_at_start')
            ->selectRaw('LEAD(stamp) OVER (PARTITION BY technician_id ORDER BY stamp, id) as next_start');
    }

    public function totals(Builder $rows): Builder
    {
        return DB::query()->fromSub($rows, 'history')->selectRaw("
            COUNT(*) as records,
            COUNT(DISTINCT CASE WHEN started_at IS NOT NULL THEN vehicle_id END) as participated_vehicles,
            COUNT(DISTINCT vehicle_id) as vehicles,
            COUNT(DISTINCT repair_order_id) as orders,
            COUNT(DISTINCT CASE WHEN started_at IS NOT NULL THEN repair_order_id END) as participated_orders,
            COUNT(DISTINCT work_item_id) as items,
            COUNT(DISTINCT CASE WHEN started_at IS NOT NULL THEN work_item_id END) as participated_items,
            COUNT(DISTINCT CASE WHEN started_at IS NOT NULL THEN technician_id END) as technicians,
            COUNT(DISTINCT CASE WHEN started_at IS NOT NULL AND item_status = 'COMPLETED' THEN work_item_id END) as completed_items,
            COUNT(CASE WHEN started_at IS NOT NULL AND status = 'COMPLETED' THEN 1 END) as completed_assignments,
            COUNT(CASE WHEN started_at IS NOT NULL AND role = 'LEAD' THEN 1 END) as lead_count,
            COUNT(CASE WHEN started_at IS NOT NULL AND role = 'ASSISTANT' THEN 1 END) as assistant_count,
            SUM(CASE WHEN overlaps = 0 THEN actual_seconds END) as actual_seconds,
            COUNT(CASE WHEN overlaps = 1 THEN 1 END) as overlaps_count,
            COUNT(CASE WHEN invalid_interval = 1 THEN 1 END) as invalid_count,
            MAX(started_at) as last_participation_at,
            MAX(reference_at) as latest_record_at
        ");
    }

    public function formatTotals(stdClass $row): array
    {
        $result = [];
        foreach (['records', 'vehicles', 'participated_vehicles', 'orders', 'participated_orders', 'items', 'participated_items',
            'technicians', 'completed_items', 'completed_assignments', 'lead_count', 'assistant_count', 'overlaps_count', 'invalid_count'] as $field) {
            $result[$field] = (int) $row->{$field};
        }

        return $result + [
            'actual_seconds' => $row->actual_seconds === null ? null : (int) $row->actual_seconds,
            'last_participation_at' => $this->date($row->last_participation_at),
        ];
    }

    public function detail(stdClass $row): array
    {
        $snapshot = json_decode($row->page_snapshot ?? $row->snapshot ?? '{}', true) ?? [];

        return [
            'assignment_id' => $row->assignment_id === null ? null : (int) $row->assignment_id,
            'work_item_id' => (int) $row->work_item_id,
            'repair_order_id' => (int) $row->repair_order_id,
            'repair_order_code' => $row->repair_order_code,
            'order_status' => $row->order_status,
            'item_status' => $row->item_status,
            'vehicle_id' => (int) $row->vehicle_id,
            'license_plate' => $row->license_plate,
            'technician_id' => (int) $row->technician_id,
            'source' => $row->source,
            'role' => $row->role,
            'status' => $row->status,
            'technician_name' => $snapshot['technician_name'] ?? $row->legacy_name ?? $row->technician_name,
            'order_customer_name' => $row->order_customer_name,
            'service_name' => $snapshot['service_name'] ?? $row->service_name,
            'item_description' => $snapshot['work_item_description'] ?? $row->item_description,
            'historical_labels' => [
                'technician' => isset($snapshot['technician_name']) || $row->legacy_name !== null,
                'service' => isset($snapshot['service_name']),
                'item' => isset($snapshot['work_item_description']),
            ],
            'planned_start' => $this->date($row->planned_start),
            'planned_end' => $this->date($row->planned_end),
            'assigned_at' => $this->date($row->assigned_at),
            'started_at' => $this->date($row->started_at),
            'ended_at' => $this->date($row->ended_at),
            'reference_at' => $this->date($row->reference_at),
            'actual_seconds' => $row->overlaps || $row->actual_seconds === null ? null : (int) $row->actual_seconds,
            'overlaps' => (bool) $row->overlaps,
            'invalid_interval' => (bool) $row->invalid_interval,
        ];
    }

    private function date(?string $date): ?string
    {
        return $date === null ? null : Carbon::parse($date, 'UTC')->toISOString();
    }
}
