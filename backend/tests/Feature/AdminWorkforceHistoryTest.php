<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\TechnicianProfile;
use App\Models\Vehicle;
use App\Models\WorkingHour;
use App\Models\WorkItem;
use App\Models\WorkItemAssignment;
use App\Models\WorkItemAssignmentEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AdminWorkforceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/workforce-history';

    public function test_aggregates_distinct_items_and_clips_actual_intervals_at_vietnam_month_boundary(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $this->travelTo(Carbon::parse('2026-12-03 01:00:00 UTC'));
        $order = $this->order();
        $order->update(['status' => RepairOrder::CLOSED]);
        $service = Service::factory()->create();
        $item = $this->item($order, $service);
        $item->update(['status' => 'COMPLETED']);
        $lead = $this->technician();
        $first = $this->assignment($item, $lead, '2026-11-30 16:30:00', '2026-11-30 17:30:00', 'REPLACED');
        $this->assignment($item, $lead, '2026-11-30 17:30:00', '2026-11-30 17:50:00', 'CANCELLED');
        $this->assignment($item, $this->technician(), null, null, 'CANCELLED', 'ASSISTANT');
        $this->assignment($item, $this->technician(), '2026-12-01 02:00:00', null, 'IN_PROGRESS', 'ASSISTANT');
        $this->assignment($this->item($order, $service), $lead, '2026-12-01 04:00:00', '2026-12-01 04:00:00');
        foreach (['ASSIGNED', 'STARTED', 'REPLACED'] as $event) {
            $this->event($first, $event);
        }

        $period = '?date_from=2026-12-01&date_to=2026-12-01';
        $this->getJson(self::URL.'/vehicles/'.$order->vehicle_id.$period)
            ->assertOk()->assertJsonPath('summary.actual_seconds', 3000)
            ->assertJsonPath('summary.orders', 1)->assertJsonPath('summary.items', 2)
            ->assertJsonPath('summary.technicians', 2)->assertJsonPath('summary.completed_items', 1)
            ->assertJsonPath('summary.assistant_count', 1)->assertJsonPath('summary.lead_count', 3)
            ->assertJsonPath('data.0.order_status', RepairOrder::CLOSED);
        $this->getJson(self::URL.'/technicians/'.$lead->id.$period)
            ->assertOk()->assertJsonPath('summary.participated_items', 2)->assertJsonPath('summary.records', 3);
        $this->getJson(self::URL.'/vehicles/'.$order->vehicle_id.$period.'&participation=NOT_STARTED&status=CANCELLED&role=ASSISTANT')
            ->assertOk()->assertJsonPath('summary.records', 1)->assertJsonPath('summary.assistant_count', 0)
            ->assertJsonPath('summary.actual_seconds', null)->assertJsonPath('data.0.started_at', null);
        $this->getJson(self::URL.'/vehicles'.$period)
            ->assertOk()->assertJsonPath('data.0.last_participation_at', '2026-12-01T04:00:00.000000Z')
            ->assertJsonPath('data.0.overlaps_count', 0)->assertJsonPath('data.0.actual_seconds', 3000);
        $this->getJson(self::URL.'/summary?date_from=2026-11-30&date_to=2026-11-30')
            ->assertOk()->assertJsonPath('data.actual_seconds', 1800);
        $this->getJson(self::URL.'/assignments/'.$first->id.'/events?per_page=1&page=2')
            ->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('data.0.event_type', 'STARTED');
    }

    public function test_snapshot_search_and_legacy_projection_preserve_deleted_and_inactive_entities(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $order = $this->order();
        $vehicle = Vehicle::findOrFail($order->vehicle_id);
        $vehicle->delete();
        $service = Service::factory()->create(['name' => 'Current brakes']);
        $tech = $this->technician();
        $tech->employee->update(['full_name' => 'Current technician', 'status' => 'INACTIVE']);
        $item = $this->item($order, $service);
        $item->update(['technician_id' => $tech->id]);
        $assignment = $this->assignment($item, $tech, '2026-12-01 02:00:00', '2026-12-01 03:00:00');
        $this->event($assignment, 'ASSIGNED', ['technician_name' => 'Original worker', 'service_name' => 'Old brakes', 'work_item_description' => 'Old item']);
        $legacy = $this->item($order, $service);
        $legacy->update(['technician_id' => $tech->id, 'started_at' => '2026-12-01 06:00:00']);

        foreach ([$vehicle->vin, $vehicle->license_plate, $order->repair_order_code, $order->customer->phone, $order->customer->full_name, 'Original worker', 'Old brakes'] as $term) {
            $this->getJson(self::URL.'/vehicles?search='.rawurlencode($term))->assertOk()->assertJsonPath('meta.total', 1);
        }
        $this->getJson(self::URL.'/vehicles?search=%25')->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::URL.'/vehicles/'.$vehicle->id.'?source=LEGACY')
            ->assertOk()->assertJsonPath('summary.records', 1)->assertJsonPath('summary.technicians', 0)
            ->assertJsonPath('data.0.work_item_id', $legacy->id)->assertJsonPath('data.0.role', null)
            ->assertJsonPath('data.0.started_at', null)->assertJsonPath('summary.actual_seconds', null);
        $this->getJson(self::URL.'/technicians/'.$tech->id.'?source=SYSTEM&role=LEAD&status=COMPLETED&participation=STARTED&service_id='.$service->id)
            ->assertOk()->assertJsonPath('entity.employee_status', 'INACTIVE')->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.technician_name', 'Original worker')->assertJsonPath('data.0.service_name', 'Old brakes')
            ->assertJsonPath('data.0.item_description', 'Old item')->assertJsonPath('data.0.historical_labels.technician', true);
        $this->getJson(self::URL.'/technicians?per_page=1')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson(self::URL.'/technicians?per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 2)->assertJsonCount(0, 'data');
    }

    public function test_overlap_is_flagged_across_vehicles_and_distinguished_from_negative_and_zero_intervals(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $order = $this->order();
        $other = $this->order();
        $service = Service::factory()->create();
        $item = $this->item($order, $service);
        $tech = $this->technician();
        $this->assignment($item, $tech, '2026-12-01 02:00:00', '2026-12-01 03:00:00');
        $this->assignment($this->item($other, $service), $tech, '2026-12-01 02:30:00', '2026-12-01 04:00:00');
        $this->assignment($item, $tech, '2026-12-01 05:00:00', '2026-12-01 04:45:00');
        $this->assignment($item, $tech, '2026-12-01 06:00:00', '2026-12-01 06:00:00');

        $this->getJson(self::URL.'/vehicles/'.$order->vehicle_id.'?per_page=1&page=2')
            ->assertOk()->assertJsonPath('summary.overlaps_count', 1)->assertJsonPath('summary.invalid_count', 1)
            ->assertJsonPath('summary.actual_seconds', 0)->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.invalid_interval', true)->assertJsonPath('data.0.actual_seconds', null);
        $this->getJson(self::URL.'/summary')->assertOk()->assertJsonPath('data.vehicles', 2)
            ->assertJsonPath('data.overlaps_count', 2)->assertJsonPath('data.actual_seconds', 0);
    }

    public function test_first_system_assignment_preserves_legacy_link_and_work_order_customer(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $this->travelTo(Carbon::parse('2026-12-07 01:00:00 UTC'));
        WorkingHour::query()->create(['day_of_week' => 1, 'open_time' => '08:00', 'close_time' => '17:00', 'is_active' => true]);
        $order = $this->order();
        $priorOwner = $order->customer->full_name;
        $newOwner = Customer::factory()->create(['full_name' => 'New vehicle owner']);
        Vehicle::findOrFail($order->vehicle_id)->update(['customer_id' => $newOwner->id]);
        $service = Service::factory()->create(['specialty_requirements_configured' => true]);
        $item = $this->item($order, $service);
        $legacy = $this->technician();
        $legacy->employee->update(['full_name' => 'Recorded legacy worker']);
        $replacement = $this->technician();
        $replacement->update(['is_available' => true]);
        $replacement->employee->update(['status' => 'ACTIVE']);
        $item->update(['technician_id' => $legacy->id, 'standard_minutes' => 30]);

        $this->postJson('/api/work-items/'.$item->id.'/staff-assignments', [
            'role' => 'LEAD', 'technician_id' => $replacement->id,
            'planned_start' => '2026-12-07T09:00', 'planned_end' => '2026-12-07T09:30',
        ])->assertCreated();
        $this->assertSame($replacement->id, $item->refresh()->technician_id);
        $legacy->employee->update(['full_name' => 'Updated worker name', 'status' => 'INACTIVE']);

        $this->getJson(self::URL.'/vehicles/'.$order->vehicle_id)
            ->assertOk()->assertJsonPath('entity.customer_name', 'New vehicle owner')
            ->assertJsonPath('summary.records', 2)->assertJsonPath('summary.items', 1)->assertJsonPath('summary.actual_seconds', null);
        $this->getJson(self::URL.'/vehicles/'.$order->vehicle_id.'?source=LEGACY&search=Recorded%20legacy%20worker')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.technician_id', $legacy->id)
            ->assertJsonPath('data.0.technician_name', 'Recorded legacy worker')->assertJsonPath('data.0.historical_labels.technician', true)
            ->assertJsonPath('data.0.order_customer_name', $priorOwner)->assertJsonPath('data.0.role', null)
            ->assertJsonPath('data.0.assignment_id', null)->assertJsonPath('data.0.started_at', null);
        $this->getJson(self::URL.'/technicians/'.$legacy->id.'?source=LEGACY')
            ->assertOk()->assertJsonPath('summary.records', 1)->assertJsonPath('summary.participated_items', 0);
    }

    public function test_year_boundary_and_anomalies_have_consistent_row_and_summary_hours(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $this->travelTo(Carbon::parse('2027-01-02 00:00:00 UTC'));
        $order = $this->order();
        $service = Service::factory()->create();
        $item = $this->item($order, $service);
        $tech = $this->technician();
        $this->assignment($item, $tech, '2026-12-31 16:00:00', '2026-12-31 18:00:00');
        $other = $this->order();
        $this->assignment($this->item($other, $service), $tech, '2026-12-31 15:30:00', '2026-12-31 16:30:00', 'REPLACED');
        $this->assignment($item, $this->technician(), '2027-01-01 03:00:00', '2027-01-03 03:00:00');
        $this->assignment($item, $this->technician(), null, '2027-01-01 03:00:00');
        $item->update(['service_id' => null]);

        $url = self::URL.'/vehicles/'.$order->vehicle_id;
        $this->getJson($url.'?date_from=2026-12-31&date_to=2026-12-31&status=COMPLETED&per_page=1')
            ->assertOk()->assertJsonPath('summary.overlaps_count', 1)->assertJsonPath('summary.actual_seconds', null)
            ->assertJsonPath('data.0.overlaps', true)->assertJsonPath('data.0.actual_seconds', null);
        $this->getJson($url.'?date_from=2027-01-01&date_to=2027-01-01')
            ->assertOk()->assertJsonPath('summary.actual_seconds', 3600)->assertJsonPath('summary.overlaps_count', 0)
            ->assertJsonPath('summary.invalid_count', 1)->assertJsonPath('summary.completed_items', 0)
            ->assertJsonPath('summary.completed_assignments', 2)->assertJsonPath('data.0.actual_seconds', null)
            ->assertJsonPath('data.1.service_name', null)->assertJsonPath('data.1.historical_labels.service', false);
    }

    public function test_access_validation_and_empty_results(): void
    {
        $urls = ['/summary', '/options', '/vehicles', '/vehicles/999', '/technicians', '/technicians/999', '/assignments/999/events'];
        foreach ($urls as $url) {
            $this->getJson(self::URL.$url)->assertUnauthorized()->assertJsonMissingPath('data');
            $this->get(self::URL.$url)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
        }
        foreach (['customer', 'advisor', 'technician'] as $role) {
            $this->actingAs(Account::factory()->{$role}()->create());
            foreach ($urls as $url) {
                $this->getJson(self::URL.$url)->assertForbidden();
            }
        }
        $this->actingAs(Account::factory()->admin()->create(['status' => Account::STATUS_LOCKED]));
        foreach ($urls as $url) {
            $this->getJson(self::URL.$url)->assertForbidden()->assertJsonMissingPath('data');
        }
        $this->actingAs(Account::factory()->admin()->create());
        $this->getJson(self::URL.'/vehicles?role=INVALID&date_to=2026-02-31&per_page=101')->assertUnprocessable()
            ->assertJsonValidationErrors(['role', 'date_to', 'per_page']);
        $this->getJson(self::URL.'/vehicles?date_from=2026-12-02&date_to=2026-12-01')->assertUnprocessable()
            ->assertJsonValidationErrors('date_to');
        foreach (['/vehicles/999', '/technicians/999', '/assignments/999/events'] as $url) {
            $this->getJson(self::URL.$url)->assertNotFound()->assertJsonMissingPath('trace');
        }
        $this->getJson(self::URL.'/summary?date_from=0999-01-01&date_to=9999-12-31')->assertUnprocessable()
            ->assertJsonValidationErrors(['date_from', 'date_to']);
        $this->getJson(self::URL.'/options')->assertOk()->assertJsonStructure(['technicians', 'services']);
        $this->getJson(self::URL.'/summary')->assertOk()->assertJsonPath('data.records', 0)->assertJsonPath('data.actual_seconds', null);
        $this->getJson(self::URL.'/vehicles')->assertOk()->assertJsonCount(0, 'data');
    }

    private function order(): RepairOrder
    {
        $customer = Customer::factory()->create();

        return RepairOrder::query()->create([
            'repair_order_code' => fake()->unique()->regexify('QA-[A-Z0-9]{10}'),
            'customer_id' => $customer->id, 'vehicle_id' => Vehicle::factory()->create(['customer_id' => $customer->id])->id,
            'advisor_id' => Employee::factory()->create()->id, 'status' => RepairOrder::IN_PROGRESS,
        ]);
    }

    private function item(RepairOrder $order, Service $service): WorkItem
    {
        return $order->workItems()->create(['service_id' => $service->id, 'description' => 'QA service step']);
    }

    private function technician(): TechnicianProfile
    {
        $account = Account::factory()->technician()->create();
        $employee = Employee::factory()->create(['account_id' => $account->id]);

        return TechnicianProfile::factory()->create(['employee_id' => $employee->id]);
    }

    private function assignment(WorkItem $item, TechnicianProfile $tech, ?string $start, ?string $end, string $status = 'COMPLETED', string $role = 'LEAD'): WorkItemAssignment
    {
        return WorkItemAssignment::query()->create([
            'work_item_id' => $item->id, 'technician_id' => $tech->id, 'role' => $role, 'status' => $status,
            'planned_start' => '2026-11-30 17:00:00', 'planned_end' => '2026-11-30 18:00:00',
            'assigned_at' => '2026-11-30 17:00:00', 'started_at' => $start, 'ended_at' => $end,
        ]);
    }

    private function event(WorkItemAssignment $assignment, string $type, array $values = []): void
    {
        WorkItemAssignmentEvent::query()->create([
            'assignment_id' => $assignment->id, 'event_type' => $type, 'occurred_at' => '2026-11-30 18:00:00',
            'new_values' => $values, 'reason' => 'QA',
        ]);
    }
}
