<?php

namespace Tests\Feature;

use App\Jobs\DeliverPasswordResetOtp;
use App\Mail\PasswordResetOtpMail;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\PasswordResetLimit;
use App\Models\PasswordResetOtp;
use App\Services\PasswordResetService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\TestCase;

class PasswordResetOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_valid_otp_is_consumed_with_password_and_token_changes_atomically(): void
    {
        $account = $this->account();
        $account->createToken('existing-device');
        $otp = $this->createOtp($account);

        $response = $this->resetPassword($account->email, '123456');

        $response->assertOk()
            ->assertJsonMissingPath('otp');
        $this->assertTrue(Hash::check('NewPassword123', $account->fresh()->password_hash));
        $this->assertNotNull($otp->fresh()->used_at);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertSame(0, $account->passwordResetLimit()->value('failed_attempts'));
    }

    public function test_transaction_rollback_restores_the_otp_password_and_existing_tokens(): void
    {
        $account = $this->account();
        $account->createToken('existing-device');
        $otp = $this->createOtp($account);
        $throwAfterPasswordWrite = true;

        DB::listen(function (QueryExecuted $query) use (&$throwAfterPasswordWrite): void {
            if ($throwAfterPasswordWrite
                && preg_match('/^update ["`]accounts["`] set/i', trim($query->sql)) === 1) {
                $throwAfterPasswordWrite = false;
                throw new RuntimeException('Injected rollback test failure.');
            }
        });

        try {
            app(PasswordResetService::class)->resetPassword($account->email, '123456', 'NewPassword123');
            $this->fail('Expected the injected database failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected rollback test failure.', $exception->getMessage());
        }

        $this->assertTrue(Hash::check('OldPassword123', $account->fresh()->password_hash));
        $this->assertNull($otp->fresh()->used_at);
        $this->assertSame(1, $account->tokens()->count());
    }

    public function test_expired_used_wrong_and_unknown_otps_share_the_same_response(): void
    {
        $unknown = $this->resetPassword('missing@example.test', '123456')->assertUnprocessable();
        $account = $this->account();
        $expired = $this->createOtp($account, expiresAt: now()->subSecond());
        $expiredResponse = $this->resetPassword($account->email, '123456')->assertUnprocessable();

        $this->assertNotNull($expired->fresh()->used_at);
        $usedAccount = $this->account();
        $this->createOtp($usedAccount, usedAt: now());
        $usedResponse = $this->resetPassword($usedAccount->email, '123456')->assertUnprocessable();

        $wrongAccount = $this->account();
        $this->createOtp($wrongAccount);
        $wrongResponse = $this->resetPassword($wrongAccount->email, '654321')->assertUnprocessable();

        $this->assertSame($unknown->json('message'), $expiredResponse->json('message'));
        $this->assertSame($unknown->json('message'), $usedResponse->json('message'));
        $this->assertSame($unknown->json('message'), $wrongResponse->json('message'));
        $this->assertSame('Mã OTP không hợp lệ hoặc đã hết hạn.', $unknown->json('message'));
    }

    public function test_forgot_password_uses_the_same_response_for_existing_and_unknown_accounts(): void
    {
        $account = $this->account();
        $existing = $this->postJson('/api/forgot-password', ['email' => $account->email])->assertOk();
        $missing = $this->postJson('/api/forgot-password', ['email' => 'missing@example.test'])->assertOk();

        $this->assertSame($existing->json(), $missing->json());
        $this->assertArrayNotHasKey('otp', $existing->json());
        Mail::assertSent(PasswordResetOtpMail::class, 1);
    }

    public function test_fourth_send_is_refused_and_each_new_code_invalidates_the_previous_one(): void
    {
        $account = $this->account();
        $service = app(PasswordResetService::class);

        for ($i = 0; $i < PasswordResetService::SEND_LIMIT; $i++) {
            $this->assertSame(PasswordResetService::SEND_SCHEDULED, $service->sendOtp($account));
        }

        $this->assertSame(PasswordResetService::SEND_RATE_LIMITED, $service->sendOtp($account));
        $this->assertSame(PasswordResetService::SEND_LIMIT, (int) $account->passwordResetLimit()->value('send_count'));
        $this->assertSame(1, PasswordResetOtp::query()->where('account_id', $account->id)->whereNull('used_at')->count());
        $this->assertSame(PasswordResetService::SEND_LIMIT - 1, PasswordResetOtp::query()->where('account_id', $account->id)->whereNotNull('used_at')->count());

        Mail::assertSent(PasswordResetOtpMail::class, PasswordResetService::SEND_LIMIT);
    }

    public function test_fifth_wrong_attempt_locks_for_fifteen_minutes_and_invalidates_otp(): void
    {
        $this->travelTo(now()->startOfSecond());
        $account = $this->account();
        $otp = $this->createOtp($account, expiresAt: now()->addMinutes(30));

        for ($i = 0; $i < PasswordResetService::MAX_FAILED_ATTEMPTS; $i++) {
            $this->resetPassword($account->email, '654321')->assertUnprocessable();
        }

        $limit = $account->passwordResetLimit()->firstOrFail();
        $this->assertSame(PasswordResetService::MAX_FAILED_ATTEMPTS, $limit->failed_attempts);
        $this->assertTrue($limit->locked_until->equalTo(now()->addMinutes(PasswordResetService::LOCK_MINUTES)));
        $this->assertNotNull($otp->fresh()->used_at);

        $this->travel(16)->minutes();
        $response = $this->resetPassword($account->email, '123456')->assertUnprocessable();
        $this->assertSame('Mã OTP không hợp lệ hoặc đã hết hạn.', $response->json('message'));
        $this->assertNull($limit->fresh()->locked_until);
        $this->assertSame(0, $limit->fresh()->failed_attempts);
        $this->assertNotNull($otp->fresh()->used_at);
    }

    public function test_send_window_rolls_over_after_fifteen_minutes_without_resetting_failures_early(): void
    {
        $account = $this->account();
        $limit = PasswordResetLimit::query()->create([
            'account_id' => $account->id,
            'send_count' => PasswordResetService::SEND_LIMIT,
            'send_window_started_at' => now()->subMinutes(16),
            'failed_attempts' => 2,
        ]);

        $this->assertSame(PasswordResetService::SEND_SCHEDULED, app(PasswordResetService::class)->sendOtp($account));
        $limit->refresh();
        $this->assertSame(1, $limit->send_count);
        $this->assertSame(2, $limit->failed_attempts);

    }

    public function test_admin_resends_remain_unlimited_per_account_are_audited_and_do_not_reset_an_active_lock(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = Account::factory()->admin()->create();
        $target = $this->account();
        Sanctum::actingAs($admin);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson("/api/admin/accounts/{$target->id}/reset-password")->assertOk();
        }

        $this->assertSame(4, AuditLog::query()
            ->where('action', 'account.password_reset_otp_resent')
            ->where('account_id', $admin->id)
            ->where('auditable_type', Account::class)
            ->where('auditable_id', $target->id)
            ->count());
        $audit = AuditLog::query()
            ->where('action', 'account.password_reset_otp_resent')
            ->where('account_id', $admin->id)
            ->where('auditable_type', Account::class)
            ->where('auditable_id', $target->id)
            ->firstOrFail();
        $this->assertNotNull($audit->created_at);
        $this->assertSame(['result' => PasswordResetService::SEND_SCHEDULED], $audit->new_values);
        $this->assertSame(0, (int) $target->passwordResetLimit()->value('send_count'));
        $this->assertSame(1, PasswordResetOtp::query()->where('account_id', $target->id)->whereNull('used_at')->count());
        $this->assertSame(3, PasswordResetOtp::query()->where('account_id', $target->id)->whereNotNull('used_at')->count());

        $lockedUntil = now()->addMinutes(PasswordResetService::LOCK_MINUTES);
        $target->passwordResetLimit()->update([
            'failed_attempts' => PasswordResetService::MAX_FAILED_ATTEMPTS,
            'locked_until' => $lockedUntil,
        ]);

        $this->postJson("/api/admin/accounts/{$target->id}/reset-password")
            ->assertStatus(423);
        $this->assertTrue($target->passwordResetLimit()->firstOrFail()->locked_until->equalTo($lockedUntil));

        Mail::assertSent(PasswordResetOtpMail::class, 4);
    }

    public function test_non_admin_cannot_use_admin_resend_endpoint(): void
    {
        $target = $this->account();
        Sanctum::actingAs($this->account());

        $this->postJson("/api/admin/accounts/{$target->id}/reset-password")->assertForbidden();
    }

    public function test_email_failure_logs_only_account_id_and_exception_type_and_invalidates_the_code(): void
    {
        $account = $this->account();
        Mail::shouldReceive('to')
            ->once()
            ->with($account->email)
            ->andThrow(new RuntimeException('private SMTP diagnostic and OTP 123456'));
        Log::shouldReceive('error')
            ->once()
            ->with('Password reset OTP email delivery failed.', [
                'account_id' => $account->id,
                'exception_type' => RuntimeException::class,
            ]);

        $response = $this->postJson('/api/forgot-password', ['email' => $account->email])->assertOk();

        $this->assertSame('Nếu email tồn tại trong hệ thống, mã OTP sẽ được gửi đến email.', $response->json('message'));
        $this->assertStringNotContainsString('private SMTP diagnostic', $response->getContent());
        $this->assertSame(0, PasswordResetOtp::query()->where('account_id', $account->id)->whereNull('used_at')->count());
    }

    public function test_queued_delivery_does_not_serialize_the_plaintext_otp(): void
    {
        $serialized = serialize(new DeliverPasswordResetOtp(17, 29, '314159'));

        $this->assertStringNotContainsString('314159', $serialized);
    }

    public function test_queued_delivery_does_not_send_an_otp_invalidated_by_a_later_resend(): void
    {
        Queue::fake();
        $account = $this->account();
        $service = app(PasswordResetService::class);
        $service->sendOtp($account);
        $staleOtp = PasswordResetOtp::query()->where('account_id', $account->id)->firstOrFail();
        $service->sendOtp($account);

        (new DeliverPasswordResetOtp($account->id, $staleOtp->id, '314159'))->handle();

        Mail::assertNothingSent();
    }

    private function account(): Account
    {
        return Account::factory()->create([
            'email' => 'otp-'.Str::uuid().'@example.test',
            'password_hash' => Hash::make('OldPassword123'),
            'role' => Account::ROLE_CUSTOMER,
            'status' => Account::STATUS_ACTIVE,
        ]);
    }

    private function createOtp(
        Account $account,
        string $code = '123456',
        ?Carbon $expiresAt = null,
        ?Carbon $usedAt = null,
    ): PasswordResetOtp {
        return PasswordResetOtp::query()->create([
            'account_id' => $account->id,
            'otp_hash' => Hash::make($code),
            'expires_at' => $expiresAt ?? now()->addMinutes(PasswordResetService::TTL_MINUTES),
            'used_at' => $usedAt,
        ]);
    }

    private function resetPassword(string $email, string $otp)
    {
        return $this->postJson('/api/reset-password', [
            'email' => $email,
            'otp' => $otp,
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ]);
    }
}
