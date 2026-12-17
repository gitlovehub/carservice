<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\TechnicianProfile;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MaintenanceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/admin/maintenance-history';

    public function test_list_searches_vehicle_and_customer_and_counts_distinct_visits(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 20)->startOfDay());
        $this->actingAs(Account::factory()->admin()->create());
        $customer = Customer::factory()->create(['full_name' => 'Nguyen History', 'phone' => '0912345678']);
        $vehicle = Vehicle::factory()->create([
            'customer_id' => $customer->id, 'license_plate' => '51A12345', 'vin' => '1HGCM82633A004352',
        ]);
        $first = $this->order($vehicle, RepairOrder::COMPLETED, '2026-11-30 17:05:00');
        $this->order($vehicle, RepairOrder::HANDED_OVER, '2026-12-04 08:00:00');
        $other = Vehicle::factory()->create();
        $this->order($other, RepairOrder::COMPLETED, '2026-11-30 16:59:59');
        $this->order(Vehicle::factory()->create(), RepairOrder::IN_PROGRESS);
        $service = Service::factory()->create();
        foreach ([1, 2] as $step) {
            $stepId = DB::table('service_steps')->insertGetId([
                'service_id' => $service->id, 'step_order' => $step, 'name' => "Step {$step}", 'standard_minutes' => 15,
            ]);
            $first->workItems()->create(['service_id' => $service->id, 'service_step_id' => $stepId, 'description' => "Step {$step}"]);
        }

        foreach (['51A12345', '1HGCM82633A004352', 'Nguyen History', '0912345678'] as $search) {
            $this->getJson(self::API.'?'.http_build_query(['search' => $search]))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $vehicle->id)
                ->assertJsonPath('data.0.visit_count', 2)->assertJsonPath('data.0.last_completed_at', '2026-12-04T08:00:00.000000Z')
                ->assertJsonPath('summary.vehicles', 2)->assertJsonPath('summary.visits', 3)->assertJsonPath('summary.visits_this_month', 2);
        }

        $this->getJson(self::API.'?date_from=2026-12-01&date_to=2026-12-01')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $vehicle->id);
        $this->getJson(self::API.'?status=COMPLETED&service_id='.$service->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.visit_count', 1);
        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$first->id)
            ->assertOk()->assertJsonCount(1, 'data.services')->assertJsonCount(2, 'data.work_items');
        $this->getJson(self::API.'?page=2&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.id', $other->id);
        $this->getJson(self::API.'?search=%25')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_month_boundaries_distinct_vehicles_and_closed_orders(): void
    {
        // The garage is already in December, while the UTC date is still November 30.
        $this->travelTo(Carbon::parse('2026-11-30 17:00:00', 'UTC'));
        $this->actingAs(Account::factory()->admin()->create());

        $vehicle = Vehicle::factory()->create();
        $this->order($vehicle, RepairOrder::COMPLETED, '2026-11-30 16:59:59');
        $start = $this->order($vehicle, RepairOrder::COMPLETED, '2026-11-30 17:00:00');
        $last = $this->order($vehicle, RepairOrder::HANDED_OVER, '2026-12-31 16:59:59');
        $this->order($vehicle, RepairOrder::HANDED_OVER, '2026-12-31 17:00:00');
        $closedVehicle = Vehicle::factory()->create();
        $closed = $this->order($closedVehicle, RepairOrder::CLOSED);
        $closed->workItems()->create(['description' => 'One completed item on an abandoned order', 'status' => 'COMPLETED']);

        foreach ([Service::factory()->create(), Service::factory()->create()] as $service) {
            $start->workItems()->create(['service_id' => $service->id, 'description' => 'Recorded service']);
        }

        $this->getJson(self::API.'?date_from=2026-12-01&date_to=2026-12-31')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.visit_count', 2)
            ->assertJsonPath('data.0.last_completed_at', '2026-12-31T16:59:59.000000Z')
            ->assertJsonPath('summary.vehicles', 1)
            ->assertJsonPath('summary.visits', 4)
            ->assertJsonPath('summary.visits_this_month', 2);
        $this->getJson(self::API.'/'.$vehicle->id.'?page=2&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 4)->assertJsonPath('data.0.id', $last->id);
        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$start->id)->assertOk()->assertJsonCount(2, 'data.services');
        $this->getJson(self::API.'/'.$closedVehicle->id)->assertNotFound();
        $this->getJson(self::API.'/'.$closedVehicle->id.'/orders/'.$closed->id)->assertNotFound();
    }

    public function test_soft_deleted_vehicle_keeps_history_and_reads_only_recorded_data(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $vehicle = Vehicle::factory()->create();
        $finished = $this->order($vehicle, RepairOrder::HANDED_OVER);
        $pending = $this->order($vehicle, RepairOrder::IN_PROGRESS);
        $other = $this->order(Vehicle::factory()->create(), RepairOrder::COMPLETED);
        $assigned = TechnicianProfile::factory()->create();
        $performer = TechnicianProfile::factory()->create();
        $finished->assignments()->create(['technician_id' => $assigned->id, 'status' => 'COMPLETED', 'note' => 'Internal note']);
        $finished->workItems()->create(['technician_id' => $performer->id, 'description' => 'Recorded work', 'status' => 'COMPLETED']);
        $finished->workItems()->create(['description' => 'Unattributed work']);
        $partId = DB::table('parts')->insertGetId(['sku' => 'HISTORY-1', 'name' => 'Filter', 'unit' => 'piece']);
        $finished->usedParts()->create(['part_id' => $partId, 'quantity' => 1, 'unit_price' => 20000]);
        $invoice = $finished->invoice()->create([
            'invoice_code' => 'HISTORY-INV', 'status' => 'PAID', 'subtotal' => 30000, 'discount_amount' => 0, 'total_amount' => 30000,
            'voucher_code' => 'HISTORY10',
            'voucher_snapshot' => [
                'code' => 'HISTORY10', 'name' => 'Lịch sử ưu đãi', 'discount_type' => 'PERCENT',
                'discount_value' => '10.00', 'max_discount_amount' => null, 'min_order_amount' => '0.00',
            ],
        ]);
        $invoice->items()->create(['item_type' => 'PART', 'part_id' => $partId, 'description' => 'Filter', 'quantity' => 1, 'unit_price' => 30000, 'amount' => 30000]);
        $vehicle->delete();

        $this->getJson(self::API.'?search='.$vehicle->vin)->assertOk()->assertJsonPath('data.0.is_deleted', true);
        $this->getJson(self::API.'/'.$vehicle->id)->assertOk()->assertJsonPath('vehicle.is_deleted', true)
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $finished->id)
            ->assertJsonPath('data.0.invoice.voucher_code', 'HISTORY10')
            ->assertJsonPath('data.0.invoice.voucher_snapshot.name', 'Lịch sử ưu đãi');
        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$finished->id)
            ->assertOk()
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.work_items.0.technician', $performer->employee->full_name)
            ->assertJsonPath('data.work_items.1.technician', null)
            ->assertJsonPath('data.assignments.0.technician', $assigned->employee->full_name)
            ->assertJsonPath('data.used_parts.0.unit_price', '20000.00')
            ->assertJsonPath('data.invoice.items.0.amount', '30000.00')
            ->assertJsonPath('data.invoice.total_amount', '30000.00')
            ->assertJsonPath('data.invoice.voucher_code', 'HISTORY10')
            ->assertJsonPath('data.invoice.voucher_snapshot.name', 'Lịch sử ưu đãi')
            ->assertJsonMissingPath('data.assignments.0.note');
        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$pending->id)->assertNotFound();
        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$other->id)->assertNotFound();
    }

    public function test_empty_results_and_invalid_filters(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $this->getJson(self::API)->assertOk()->assertJsonPath('summary.vehicles', 0)->assertJsonPath('summary.visits', 0)
            ->assertJsonPath('summary.visits_this_month', 0)->assertJsonCount(0, 'data');
        $this->getJson(self::API.'?date_from=2026-12-04&date_to=2026-12-01&status=IN_PROGRESS&per_page=101&page=0&service_id=99999')
            ->assertUnprocessable()->assertJsonValidationErrors(['date_to', 'status', 'per_page', 'page', 'service_id']);
    }

    public function test_history_invoice_without_voucher_returns_null_snapshot_fields(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $vehicle = Vehicle::factory()->create();
        $order = $this->order($vehicle, RepairOrder::COMPLETED);
        $order->invoice()->create([
            'invoice_code' => 'HISTORY-NO-VOUCHER',
            'status' => 'PAID',
            'subtotal' => 10000,
            'discount_amount' => 0,
            'total_amount' => 10000,
        ]);

        $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$order->id)
            ->assertOk()
            ->assertJsonPath('data.invoice.voucher_code', null)
            ->assertJsonPath('data.invoice.voucher_snapshot', null);
    }

    public function test_access_is_restricted_and_customer_payload_excludes_internal_assignments(): void
    {
        $account = Account::factory()->customer()->create();
        $customer = Customer::factory()->create(['account_id' => $account->id]);
        $vehicle = Vehicle::factory()->create(['customer_id' => $customer->id]);
        $order = $this->order($vehicle, RepairOrder::COMPLETED);
        $technician = TechnicianProfile::factory()->create();
        $order->assignments()->create(['technician_id' => $technician->id, 'status' => 'ASSIGNED', 'note' => 'Internal note']);
        $order->workItems()->create(['technician_id' => $technician->id, 'description' => 'Recorded work']);

        $this->getJson(self::API)->assertUnauthorized();
        foreach ([$account, Account::factory()->advisor()->create(), Account::factory()->technician()->create(), Account::factory()->admin()->create(['status' => Account::STATUS_LOCKED])] as $unauthorized) {
            $this->actingAs($unauthorized);
            $this->getJson(self::API)->assertForbidden();
            $this->getJson(self::API.'/'.$vehicle->id)->assertForbidden();
            $this->getJson(self::API.'/'.$vehicle->id.'/orders/'.$order->id)->assertForbidden();
            $this->getJson('/api/admin/invoices/1')->assertForbidden();
        }

        $this->actingAs($account)->getJson('/api/me/repair-orders/'.$order->id)->assertOk()
            ->assertJsonMissingPath('assignments')
            ->assertJsonMissingPath('work_items.0.technician.employee.phone')
            ->assertJsonMissingPath('work_items.0.technician.employee.account_id');
    }

    private function order(Vehicle $vehicle, string $status, ?string $completedAt = null): RepairOrder
    {
        return $vehicle->repairOrders()->create([
            'repair_order_code' => 'RO-'.fake()->unique()->numerify('##########'),
            'customer_id' => $vehicle->customer_id,
            'advisor_id' => Employee::factory()->create()->id,
            'status' => $status,
            'received_at' => $completedAt ?? now(),
            'completed_at' => $completedAt,
        ]);
    }
}
