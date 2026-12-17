<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Quotation;
use App\Models\RepairOrder;
use App\Models\Vehicle;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VoucherControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_normalizes_code_and_reports_occupied_redemptions(): void
    {
        $this->actingAs(Account::factory()->admin()->create());
        $voucher = $this->postJson('/api/admin/vouchers', [
            'code' => ' spring-5 ',
            'name' => 'Giảm theo phần trăm',
            'discount_type' => Voucher::PERCENT,
            'discount_value' => 10,
            'usage_limit' => 2,
            'starts_at' => now()->subDay()->toDateTimeString(),
            'expires_at' => now()->addDay()->toDateTimeString(),
        ])->assertCreated()
            ->assertJsonPath('data.code', 'SPRING-5')
            ->json('data');

        $voucher = Voucher::query()->findOrFail($voucher['id']);
        $quotation = $this->createQuotation($voucher);
        $voucher->redemptions()->create([
            'quotation_id' => $quotation->id,
            'status' => VoucherRedemption::HELD,
            'held_at' => now(),
        ]);

        $this->getJson('/api/admin/vouchers')
            ->assertOk()
            ->assertJsonPath('data.data.0.held_count', 1)
            ->assertJsonPath('data.data.0.consumed_count', 0);

        $this->patchJson("/api/admin/vouchers/{$voucher->id}", ['usage_limit' => 0])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('usage_limit');

        $this->deleteJson("/api/admin/vouchers/{$voucher->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Voucher “SPRING-5” đã được tham chiếu nên đã chuyển sang INACTIVE, không xóa dữ liệu lịch sử.');

        $this->assertDatabaseHas('vouchers', ['id' => $voucher->id, 'status' => Voucher::INACTIVE]);
        $this->assertDatabaseHas('voucher_redemptions', [
            'quotation_id' => $quotation->id,
            'status' => VoucherRedemption::HELD,
        ]);
    }

    public function test_advisor_sees_only_currently_available_vouchers_and_has_no_write_route(): void
    {
        $available = $this->createVoucher(['code' => 'AVAILABLE']);
        $this->createVoucher(['code' => 'INACTIVE', 'status' => Voucher::INACTIVE]);
        $this->createVoucher(['code' => 'EXPIRED', 'expires_at' => now()->subMinute()]);
        $this->createVoucher(['code' => 'FULL', 'usage_limit' => 0]);

        $this->actingAs(Account::factory()->advisor()->create());
        $response = $this->getJson('/api/advisor/vouchers');
        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $available->id)
            ->assertJsonMissingPath('data.0.held_count');

        $this->postJson('/api/advisor/vouchers', [])->assertStatus(405);
    }

    private function createVoucher(array $overrides = []): Voucher
    {
        return Voucher::query()->create([
            'code' => 'VOUCHER-'.strtoupper(str()->random(8)),
            'name' => 'Voucher kiểm thử',
            'discount_type' => Voucher::FIXED,
            'discount_value' => 10000,
            'min_order_amount' => 0,
            'status' => Voucher::ACTIVE,
            ...$overrides,
        ]);
    }

    private function createQuotation(Voucher $voucher): Quotation
    {
        $advisor = Employee::factory()->create();
        $customer = Customer::factory()->create();
        $vehicle = Vehicle::factory()->create(['customer_id' => $customer->id]);
        $repairOrder = RepairOrder::query()->create([
            'repair_order_code' => 'RO-'.str()->upper(str()->random(10)),
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'advisor_id' => $advisor->id,
            'status' => RepairOrder::WAITING_APPROVAL,
            'received_at' => now(),
        ]);

        return Quotation::query()->create([
            'quotation_code' => 'QT-'.str()->upper(str()->random(10)),
            'repair_order_id' => $repairOrder->id,
            'advisor_id' => $advisor->id,
            'version' => 1,
            'type' => Quotation::TYPE_INITIAL,
            'voucher_id' => $voucher->id,
            'subtotal' => 100000,
            'discount_amount' => 10000,
            'total_amount' => 90000,
            'status' => Quotation::SENT,
        ]);
    }
}
