<?php

namespace Tests\Feature;

use App\Mail\VehicleReadyForPickupMail;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\GarageSetting;
use App\Models\Invoice;
use App\Models\RepairOrder;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PickupAppointmentTest extends TestCase
{
    use RefreshDatabase;

    private Account $advisor;

    private Customer $customer;

    private RepairOrder $repairOrder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->advisor = Account::factory()->advisor()->create();
        $employee = Employee::factory()->create(['account_id' => $this->advisor->id]);
        $this->customer = Customer::factory()->create([
            'email' => 'customer@example.com',
            'email_verified_at' => now(),
        ]);
        $vehicle = Vehicle::factory()->create(['customer_id' => $this->customer->id]);
        $this->repairOrder = RepairOrder::query()->create([
            'repair_order_code' => 'RO-PICKUP-TEST',
            'customer_id' => $this->customer->id,
            'vehicle_id' => $vehicle->id,
            'advisor_id' => $employee->id,
            'status' => RepairOrder::COMPLETED,
            'received_at' => now()->subDay(),
            'completed_at' => now(),
            'quality_checked_at' => now(),
            'requires_check_in' => false,
        ]);
        Invoice::query()->create([
            'repair_order_id' => $this->repairOrder->id,
            'invoice_code' => 'INV-PICKUP-TEST',
            'subtotal' => 100000,
            'discount_amount' => 0,
            'total_amount' => 100000,
            'status' => Invoice::PAID,
        ]);
        GarageSetting::query()->create([
            'name' => 'CarService',
            'address_line' => '123 Đường Gara',
            'ward' => 'Phường 1',
            'district' => 'Quận 1',
            'province' => 'TP. Hồ Chí Minh',
        ]);
    }

    public function test_advisor_can_manage_pickup_schedule_and_send_email_manually(): void
    {
        Mail::fake();
        $date = now()->addDay()->toDateString();

        $this->actingAs($this->advisor)
            ->getJson('/api/advisor/pickup-appointments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $this->repairOrder->id)
            ->assertJsonPath('data.0.customer_confirmation_email', 'customer@example.com');

        $this->actingAs($this->advisor)
            ->putJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule", [
                'pickup_scheduled_date' => $date,
                'pickup_scheduled_time' => '08:00',
            ])
            ->assertOk()
            ->assertJsonPath('pickup_scheduled_date', $date)
            ->assertJsonPath('pickup_scheduled_time', '08:00');

        Mail::assertNothingSent();

        $this->actingAs($this->advisor)
            ->postJson("/api/repair-orders/{$this->repairOrder->id}/pickup-email")
            ->assertOk()
            ->assertJsonPath('message', 'Đã gửi email thông báo xe sẵn sàng nhận.');

        Mail::assertSent(VehicleReadyForPickupMail::class, function (VehicleReadyForPickupMail $mail): bool {
            $html = $mail->render();

            return $mail->hasTo('customer@example.com')
                && str_contains($html, '123 Đường Gara')
                && str_contains($html, 'giấy ủy quyền')
                && ! str_contains($html, $mail->repairOrder->vehicle->license_plate);
        });
        $this->assertNotNull($this->repairOrder->fresh()->pickup_email_sent_at);
    }

    public function test_schedule_can_be_updated_and_deleted_without_deleting_the_repair_order(): void
    {
        $date = now()->addDay()->toDateString();
        $this->actingAs($this->advisor)->putJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule", [
            'pickup_scheduled_date' => $date,
            'pickup_scheduled_time' => '08:00',
        ])->assertOk();

        $this->actingAs($this->advisor)->putJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule", [
            'pickup_scheduled_date' => now()->addDays(2)->toDateString(),
            'pickup_scheduled_time' => '09:30',
        ])->assertOk()->assertJsonPath('pickup_scheduled_time', '09:30');

        $this->actingAs($this->advisor)
            ->deleteJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule")
            ->assertOk();

        $this->assertDatabaseHas('repair_orders', [
            'id' => $this->repairOrder->id,
            'pickup_scheduled_date' => null,
            'pickup_scheduled_time' => null,
            'status' => RepairOrder::COMPLETED,
        ]);
    }

    public function test_email_requires_a_schedule_ready_order_and_verified_email(): void
    {
        $this->actingAs($this->advisor)
            ->postJson("/api/repair-orders/{$this->repairOrder->id}/pickup-email")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('pickup_schedule');

        $this->repairOrder->update(['quality_checked_at' => null]);
        $this->actingAs($this->advisor)
            ->putJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule", [
                'pickup_scheduled_date' => now()->addDay()->toDateString(),
                'pickup_scheduled_time' => '08:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('repair_order');

        $this->repairOrder->update(['quality_checked_at' => now()]);
        $this->customer->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($this->advisor)->putJson("/api/repair-orders/{$this->repairOrder->id}/pickup-schedule", [
            'pickup_scheduled_date' => now()->addDay()->toDateString(),
            'pickup_scheduled_time' => '08:00',
        ])->assertOk();

        $this->actingAs($this->advisor)
            ->postJson("/api/repair-orders/{$this->repairOrder->id}/pickup-email")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customer_email');
    }
}
