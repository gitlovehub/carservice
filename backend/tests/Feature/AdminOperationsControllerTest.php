<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\RepairOrder;
use App\Models\Review;
use App\Models\ReviewReplyRevision;
use App\Models\TechnicianProfile;
use App\Models\Vehicle;
use App\Models\WorkItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class AdminOperationsControllerTest extends TestCase
{
    use RefreshDatabase;

    private Employee $advisor;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Model::unguard();
        $this->advisor = Employee::factory()->create(['full_name' => 'Cố Vấn Một']);
        Sanctum::actingAs(Account::factory()->admin()->create());
    }

    protected function tearDown(): void
    {
        Model::reguard();
        parent::tearDown();
    }

    private function order(string $status, string $name = 'Khách A', ?string $plate = null, array $extra = []): RepairOrder
    {
        $customer = Customer::factory()->create(['full_name' => $name]);
        $vehicle = Vehicle::factory()->create(['customer_id' => $customer->id, 'license_plate' => $plate ?? sprintf('29B-%03d.%02d', $this->seq + 1, $this->seq)]);

        return RepairOrder::query()->create([
            'repair_order_code' => 'RO-2026-T'.str_pad((string) ++$this->seq, 4, '0', STR_PAD_LEFT),
            'customer_id' => $customer->id, 'vehicle_id' => $vehicle->id, 'advisor_id' => $this->advisor->id,
            'status' => $status, 'received_at' => now()->subHours($this->seq),
        ] + $extra);
    }

    private function invoice(RepairOrder $order, float $total, string $status, float $paid = 0): Invoice
    {
        $invoice = Invoice::query()->create(['repair_order_id' => $order->id, 'invoice_code' => 'INV-T-'.$order->id,
            'subtotal' => $total, 'discount_amount' => 0, 'total_amount' => $total, 'status' => $status]);
        $invoice->items()->create(['item_type' => 'SERVICE', 'description' => 'Bảo dưỡng', 'quantity' => 1, 'unit_price' => $total, 'amount' => $total]);
        if ($paid > 0) {
            Payment::query()->create(['invoice_id' => $invoice->id, 'amount' => $paid, 'payment_method' => Payment::QR, 'status' => Payment::SUCCESS, 'paid_at' => now(), 'transaction_code' => 'PAY-'.$order->id]);
        }

        return $invoice;
    }

    public function test_endpoints_require_admin(): void
    {
        Sanctum::actingAs(Account::factory()->create(['role' => Account::ROLE_ADVISOR]));
        foreach (['repair-orders', 'invoices', 'invoices/1', 'payments', 'reviews', 'audit-logs'] as $path) {
            $this->getJson("/api/admin/{$path}")->assertForbidden();
        }
    }

    public function test_repair_orders_filter_search_summary_and_detail(): void
    {
        $tech = TechnicianProfile::factory()->create();
        $repair = $this->order(RepairOrder::IN_PROGRESS, 'Trần Minh Quân', '30A-123.45');
        WorkItem::query()->create(['repair_order_id' => $repair->id, 'technician_id' => $tech->id, 'description' => 'Thay má phanh', 'status' => WorkItem::IN_PROGRESS]);
        $repair->statusHistory()->create(['status' => RepairOrder::RECEIVED, 'changed_by_account_id' => $this->advisor->account_id]);
        $repair->statusHistory()->create(['status' => RepairOrder::IN_PROGRESS, 'changed_by_account_id' => $this->advisor->account_id]);
        $this->order(RepairOrder::WAITING_APPROVAL);
        $this->order(RepairOrder::HANDED_OVER);
        $this->order(RepairOrder::CLOSED);

        $response = $this->getJson('/api/admin/repair-orders')->assertOk();
        $response->assertJsonPath('meta.total', 4)
            ->assertJsonPath('summary.in_shop', 2)
            ->assertJsonPath('summary.groups.repair', 1)
            ->assertJsonPath('summary.groups.quote', 1)
            ->assertJsonPath('summary.groups.done', 1);
        $this->assertSame($tech->id, $response->json('technicians.0.id'));

        $this->getJson('/api/admin/repair-orders?group=repair')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', $repair->repair_order_code);
        $this->getJson("/api/admin/repair-orders?technician_id={$tech->id}")->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/repair-orders?search=minh qu')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/repair-orders?search=123.45')->assertJsonPath('data.0.plate', '30A-123.45');
        $this->getJson('/api/admin/repair-orders?group=nope')->assertJsonValidationErrors('group');

        $detail = $this->getJson("/api/admin/repair-orders/{$repair->id}")->assertOk()->json('data');
        $this->assertSame('Cố Vấn Một', $detail['advisor']);
        $this->assertSame('Thay má phanh', $detail['items'][0]['name']);
        $this->assertSame([RepairOrder::RECEIVED, RepairOrder::IN_PROGRESS], array_column($detail['timeline'], 'status'));
        $this->assertSame('Cố Vấn Một', $detail['timeline'][0]['by']);
    }

    public function test_invoices_payments_summary_and_detail(): void
    {
        $paid = $this->invoice($this->order(RepairOrder::HANDED_OVER, 'Lê Thu Hà'), 2_000_000, Invoice::PAID, 2_000_000);
        $this->invoice($this->order(RepairOrder::COMPLETED), 1_000_000, Invoice::PARTIALLY_PAID, 400_000);
        $this->invoice($this->order(RepairOrder::COMPLETED), 500_000, Invoice::UNPAID);
        $this->invoice($this->order(RepairOrder::CLOSED), 900_000, Invoice::CANCELLED);

        $this->getJson('/api/admin/invoices')->assertOk()
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('summary.open', 2)
            ->assertJsonPath('summary.debt', 1_100_000)
            ->assertJsonPath('summary.collected', 2_400_000);
        $this->getJson('/api/admin/invoices?status=UNPAID')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/invoices?search=thu h')->assertJsonPath('data.0.id', $paid->id)->assertJsonPath('data.0.paid', 2_000_000);

        $detail = $this->getJson("/api/admin/invoices/{$paid->id}")->assertOk()->json('data');
        $this->assertSame('Bảo dưỡng', $detail['lines'][0]['name']);
        $this->assertSame('BANK_TRANSFER', $detail['payments'][0]['method']);
        $paid->update([
            'voucher_code' => 'ADMIN10',
            'voucher_snapshot' => [
                'code' => 'ADMIN10', 'name' => 'Giảm giá Admin', 'discount_type' => 'PERCENT',
                'discount_value' => '10.00', 'max_discount_amount' => null, 'min_order_amount' => '0.00',
            ],
        ]);
        $withName = $this->getJson("/api/admin/invoices/{$paid->id}")->assertOk()
            ->assertJsonPath('data.voucher_code', 'ADMIN10')
            ->assertJsonPath('data.voucher_snapshot.name', 'Giảm giá Admin')
            ->json('data');
        $this->assertSame('10.00', $withName['voucher_snapshot']['discount_value']);

        $legacy = $this->invoice($this->order(RepairOrder::HANDED_OVER), 300_000, Invoice::PAID);
        $legacy->update([
            'voucher_code' => 'OLD10',
            'voucher_snapshot' => [
                'code' => 'OLD10', 'discount_type' => 'PERCENT', 'discount_value' => '10.00',
                'max_discount_amount' => null, 'min_order_amount' => '0.00',
            ],
        ]);
        $this->getJson("/api/admin/invoices/{$legacy->id}")->assertOk()
            ->assertJsonPath('data.voucher_snapshot.code', 'OLD10')
            ->assertJsonMissingPath('data.voucher_snapshot.name');

        $withoutVoucher = $this->invoice($this->order(RepairOrder::HANDED_OVER), 200_000, Invoice::PAID);
        $this->getJson("/api/admin/invoices/{$withoutVoucher->id}")->assertOk()
            ->assertJsonPath('data.voucher_code', null)
            ->assertJsonPath('data.voucher_snapshot', null);

        $this->getJson('/api/admin/payments')->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.method', 'BANK_TRANSFER');
    }

    public function test_date_range_uses_vietnam_days_and_scopes_lists_and_summaries(): void
    {
        // 18:00 UTC ngày 22 = 01:00 ngày 23 giờ Việt Nam.
        $inRange = $this->order(RepairOrder::IN_PROGRESS);
        $inRange->update(['received_at' => '2026-11-22 18:00:00']);
        $this->order(RepairOrder::IN_PROGRESS)->update(['received_at' => '2026-11-22 16:59:59']);
        $range = 'date_from=2026-11-23&date_to=2026-11-23';

        $this->getJson("/api/admin/repair-orders?{$range}")->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $inRange->id)
            ->assertJsonPath('summary.total', 1);
        $this->getJson('/api/admin/repair-orders?date_from=2026-11-24&date_to=2026-11-23')->assertJsonValidationErrors('date_to');

        $invoice = $this->invoice($inRange, 1_000_000, Invoice::PAID, 1_000_000);
        Invoice::query()->whereKey($invoice->id)->update(['created_at' => '2026-11-22 18:00:00']);
        Payment::query()->where('invoice_id', $invoice->id)->update(['paid_at' => '2026-11-22 18:00:00']);
        $this->getJson("/api/admin/invoices?{$range}")->assertJsonPath('meta.total', 1)->assertJsonPath('summary.collected', 1_000_000);
        $this->getJson('/api/admin/invoices?date_from=2026-11-20&date_to=2026-11-20')->assertJsonPath('meta.total', 0)->assertJsonPath('summary.collected', 0);
        $this->getJson("/api/admin/payments?{$range}")->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.plate', $inRange->vehicle->license_plate);
        $this->getJson('/api/admin/payments?date_from=2026-11-20&date_to=2026-11-20')->assertJsonPath('meta.total', 0);
    }

    public function test_reviews_can_be_found_by_vehicle(): void
    {
        $order = $this->order(RepairOrder::HANDED_OVER, plate: '51K-888.99');
        $other = $this->order(RepairOrder::HANDED_OVER, plate: '30A-111.22');
        $target = Review::query()->create(['repair_order_id' => $order->id, 'customer_id' => $order->customer_id, 'overall_rating' => 5, 'comment' => 'Tốt']);
        Review::query()->create(['repair_order_id' => $other->id, 'customer_id' => $other->customer_id, 'overall_rating' => 4, 'comment' => 'Ổn']);

        $this->getJson('/api/admin/reviews?search=888.99')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $target->id);
        $vehicleName = trim($order->vehicle->model->brand->name.' '.$order->vehicle->model->name);
        $this->assertContains($target->id, array_column($this->getJson('/api/admin/reviews?search='.urlencode($vehicleName))->json('data'), 'id'));
    }

    public function test_reviews_filters_summary_reply_and_hide(): void
    {
        $make = fn (int $rating, string $comment, bool $hidden = false) => Review::query()->create([
            'repair_order_id' => $this->order(RepairOrder::HANDED_OVER)->id, 'customer_id' => Customer::factory()->create()->id,
            'overall_rating' => $rating, 'comment' => $comment, 'is_hidden' => $hidden,
        ]);
        $five = $make(5, 'Rất tốt');
        $make(4, 'Ổn');
        $low = $make(2, 'Chờ lâu quá');
        $make(1, 'Spam', true);

        $this->getJson('/api/admin/reviews')->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('summary.visible', 3)
            ->assertJsonPath('summary.hidden', 1)
            ->assertJsonPath('summary.average', 3.67)
            ->assertJsonPath('summary.distribution.5', 1)
            ->assertJsonPath('summary.low_unreplied', 1)
            ->assertJsonPath('summary.reply_rate', 0)
            ->assertJsonMissingPath('data.0.technician')
            ->assertJsonMissingPath('data.0.technician_rating');
        $this->assertEqualsWithDelta(66.7, $this->getJson('/api/admin/reviews')->json('summary.positive_rate'), 0.01);
        $this->getJson('/api/admin/reviews?rating=low')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $low->id);
        $this->getJson('/api/admin/reviews?rating=2')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/reviews?status=hidden')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/reviews?rating=hidden')->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/reviews?search=chờ')->assertJsonPath('meta.total', 1);

        $this->postJson("/api/admin/reviews/{$low->id}/reply", ['reply' => '   '])->assertUnprocessable();
        $this->postJson("/api/admin/reviews/{$low->id}/reply", ['reply' => 'Xin lỗi anh/chị.'])->assertOk()->assertJsonPath('data.reply', 'Xin lỗi anh/chị.');
        $this->assertNotNull($low->fresh()->replied_at);
        $this->getJson('/api/admin/reviews?status=replied')->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $low->id);
        $this->getJson('/api/admin/reviews?status=unreplied')->assertJsonPath('meta.total', 2);

        $this->patchJson("/api/admin/reviews/{$five->id}", ['is_hidden' => true])->assertOk()->assertJsonPath('data.hidden', true);
        $this->getJson('/api/admin/reviews')->assertJsonPath('summary.visible', 2);
    }

    public function test_reply_notifies_customer_once_per_new_reply(): void
    {
        $account = Account::factory()->create();
        $order = $this->order(RepairOrder::HANDED_OVER);
        $order->customer->update(['account_id' => $account->id]);
        $review = Review::query()->create([
            'repair_order_id' => $order->id, 'customer_id' => $order->customer_id, 'overall_rating' => 3,
        ]);

        $this->postJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Cảm ơn anh/chị.'])->assertOk();
        $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Cảm ơn anh/chị.', 'expected_reply' => 'Cảm ơn anh/chị.'])->assertUnprocessable();

        $this->assertSame(1, Notification::query()->where('account_id', $account->id)->where('type', Notification::TYPE_REVIEW_REPLIED)->count());
        $this->assertDatabaseHas('notifications', ['account_id' => $account->id, 'repair_order_id' => $review->repair_order_id, 'type' => Notification::TYPE_REVIEW_REPLIED]);

        $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Gara đã liên hệ lại anh/chị.', 'expected_reply' => 'Cảm ơn anh/chị.'])->assertOk();
        $this->assertSame(2, Notification::query()->where('account_id', $account->id)->where('type', Notification::TYPE_REVIEW_REPLIED)->count());
    }

    private function reviewFor(array $attributes = []): Review
    {
        $order = $this->order(RepairOrder::HANDED_OVER);

        return Review::query()->create([
            'repair_order_id' => $order->id, 'customer_id' => $order->customer_id, 'overall_rating' => 3, 'comment' => 'Chờ hơi lâu',
        ] + $attributes);
    }

    public function test_editing_reply_keeps_one_current_reply_and_full_history(): void
    {
        $this->travelTo('2026-11-23 08:00:00');
        $review = $this->reviewFor();
        $this->postJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Bản một'])->assertOk()->assertJsonPath('data.reply_edited_at', null);

        $this->travelTo('2026-11-23 09:00:00');
        $this->putJson("/api/admin/reviews/{$review->id}/reply", [
            'reply' => '  Bản hai  ', 'expected_reply' => 'Bản một', 'overall_rating' => 5, 'comment' => 'Bị sửa', 'edited_at' => '2020-01-01 00:00:00',
        ])->assertOk()->assertJsonPath('data.reply', 'Bản hai');

        $fresh = $review->fresh();
        $this->assertSame(3, $fresh->overall_rating);
        $this->assertSame('Chờ hơi lâu', $fresh->comment);
        $this->assertSame('2026-11-23 08:00:00', $fresh->replied_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-23 09:00:00', $fresh->reply_edited_at->format('Y-m-d H:i:s'));

        $history = $this->getJson("/api/admin/reviews/{$review->id}/reply-history")->assertOk()->json('data');
        $this->assertSame([2, 1], array_column($history, 'version'));
        $this->assertSame('Bản hai', $history[0]['content']);
        $this->assertSame('Bản một', $history[0]['old_content']);
        $this->assertNotEmpty($history[0]['edited_by']);
        $this->assertStringStartsWith('2026-11-23T09:00:00', $history[0]['edited_at']);
    }

    public function test_legacy_reply_is_kept_as_original_version_when_first_edited(): void
    {
        $review = $this->reviewFor(['reply' => 'Phản hồi cũ', 'replied_at' => now()->subDay()]);

        $this->assertSame('Phản hồi cũ', $this->getJson("/api/admin/reviews/{$review->id}/reply-history")->json('data.0.content'));
        $this->assertDatabaseCount('review_reply_revisions', 0);

        $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Phản hồi mới', 'expected_reply' => 'Phản hồi cũ'])->assertOk();

        $history = $this->getJson("/api/admin/reviews/{$review->id}/reply-history")->json('data');
        $this->assertSame(['Phản hồi mới', 'Phản hồi cũ'], array_column($history, 'content'));
        $this->assertNull($history[1]['edited_by']);
    }

    public function test_reply_edit_rejects_invalid_stale_and_overwriting_requests(): void
    {
        $review = $this->reviewFor(['reply' => 'Hiện tại', 'replied_at' => now()]);
        $url = "/api/admin/reviews/{$review->id}/reply";

        $this->putJson($url, ['reply' => '   ', 'expected_reply' => 'Hiện tại'])->assertUnprocessable();
        $this->putJson($url, ['reply' => ' Hiện tại ', 'expected_reply' => 'Hiện tại'])->assertUnprocessable();
        $this->putJson($url, ['reply' => 'Mới', 'expected_reply' => 'Nội dung cũ'])->assertConflict();
        $this->postJson($url, ['reply' => 'Ghi đè'])->assertConflict();
        $this->putJson('/api/admin/reviews/'.$this->reviewFor()->id.'/reply', ['reply' => 'Mới', 'expected_reply' => 'x'])->assertConflict();

        $this->assertSame('Hiện tại', $review->fresh()->reply);
        $this->assertDatabaseCount('review_reply_revisions', 0);
    }

    public function test_reply_and_history_roll_back_together(): void
    {
        $review = $this->reviewFor(['reply' => 'Giữ nguyên', 'replied_at' => now()]);
        ReviewReplyRevision::creating(fn () => throw new RuntimeException('Không ghi được lịch sử'));

        $this->withoutExceptionHandling();
        try {
            $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Mới', 'expected_reply' => 'Giữ nguyên']);
            $this->fail('Yêu cầu phải thất bại khi không ghi được lịch sử.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Không ghi được lịch sử', $exception->getMessage());
        } finally {
            ReviewReplyRevision::flushEventListeners();
            ReviewReplyRevision::clearBootedModels();
        }

        $this->assertSame('Giữ nguyên', $review->fresh()->reply);
        $this->assertNull($review->fresh()->reply_edited_at);
    }

    public function test_reply_revisions_are_immutable(): void
    {
        $review = $this->reviewFor();
        $this->postJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Bản một'])->assertOk();
        $revision = ReviewReplyRevision::query()->firstOrFail();

        foreach ([fn () => $revision->update(['new_reply' => 'Sửa lịch sử']), fn () => $revision->delete()] as $change) {
            try {
                $change();
                $this->fail('Lịch sử không được thay đổi.');
            } catch (LogicException) {
                $this->assertSame('Bản một', ReviewReplyRevision::query()->findOrFail($revision->id)->new_reply);
            }
        }
    }

    public function test_only_admin_can_edit_or_view_reply_history_and_customer_sees_current_reply_only(): void
    {
        $account = Account::factory()->create(['role' => Account::ROLE_CUSTOMER]);
        $review = $this->reviewFor();
        $review->customer->update(['account_id' => $account->id]);
        $this->postJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Bản một'])->assertOk();
        $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'Bản hai', 'expected_reply' => 'Bản một'])->assertOk();

        Sanctum::actingAs(Account::factory()->create(['role' => Account::ROLE_ADVISOR]));
        $this->putJson("/api/admin/reviews/{$review->id}/reply", ['reply' => 'X', 'expected_reply' => 'Bản hai'])->assertForbidden();
        $this->getJson("/api/admin/reviews/{$review->id}/reply-history")->assertForbidden();

        Sanctum::actingAs($account);
        $this->getJson("/api/admin/reviews/{$review->id}/reply-history")->assertForbidden();
        $mine = $this->getJson('/api/me/reviews')->assertOk()->json('data.0');
        $this->assertSame('Bản hai', $mine['reply']);
        $this->assertNotNull($mine['reply_edited_at']);
        $this->assertArrayNotHasKey('reply_revisions', $mine);
        $this->assertStringNotContainsString('Bản một', json_encode($mine, JSON_UNESCAPED_UNICODE));
    }

    public function test_audit_logs_are_labelled_and_filterable(): void
    {
        $order = $this->order(RepairOrder::RECEIVED);
        $appointment = Appointment::query()->create(['appointment_code' => 'APT-T-1', 'customer_id' => $order->customer_id, 'vehicle_id' => $order->vehicle_id,
            'appointment_date' => now()->toDateString(), 'appointment_time' => '09:00:00', 'request_type' => 'MAINTENANCE', 'status' => 'CANCELLED']);
        $log = fn (string $action, array $extra = []) => AuditLog::query()->create([
            'account_id' => $this->advisor->account_id, 'action' => $action, 'auditable_type' => Appointment::class, 'auditable_id' => $appointment->id, 'ip_address' => '10.0.0.5',
        ] + $extra);
        $log('appointment.confirmed', ['old_values' => ['status' => 'PENDING'], 'new_values' => ['status' => 'CONFIRMED']]);
        $log('appointment.cancelled', ['reason' => 'Khách bận']);

        $rows = $this->getJson('/api/admin/audit-logs')->assertOk()->json('data');
        $this->assertCount(2, $rows);
        $cancel = collect($rows)->firstWhere('action', 'appointment.cancelled');
        $this->assertSame('DELETE', $cancel['category']);
        $this->assertSame('Lịch hẹn APT-T-1', $cancel['target']);
        $this->assertSame('Cố Vấn Một', $cancel['actor']);
        $this->assertStringContainsString('Lý do: Khách bận', $cancel['detail']);
        $this->assertStringContainsString('PENDING → CONFIRMED', collect($rows)->firstWhere('action', 'appointment.confirmed')['detail']);

        $this->getJson('/api/admin/audit-logs?category=STATUS')->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/audit-logs?search=Cố Vấn')->assertJsonCount(2, 'data');
    }
}
