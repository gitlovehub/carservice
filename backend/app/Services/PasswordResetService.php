<?php

namespace App\Services;

use App\Jobs\DeliverPasswordResetOtp;
use App\Models\Account;
use App\Models\PasswordResetLimit;
use App\Models\PasswordResetOtp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
<<<<<<< HEAD
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
=======
use Throwable;
>>>>>>> 9cf1a1c00b3835dc8e14e26ba630e759a658e587

/**
 * Phát mã OTP đặt lại mật khẩu (6 số, hạn 5 phút) và gửi email.
 * Dùng cho "Quên mật khẩu" và khi Admin gửi email kích hoạt / đặt lại mật khẩu cho tài khoản.
 */
class PasswordResetService
{
    private static ?string $dummyOtpHash = null;

    public const TTL_MINUTES = 5;

<<<<<<< HEAD
    /** Số lần nhập sai tối đa cho một mã; vượt thì mã bị huỷ, phải yêu cầu mã mới (chống dò 6 số). */
    public const MAX_ATTEMPTS = 5;

    /** @return bool true nếu gửi email thành công */
    public function sendOtp(Account $account): bool
    {
        // Huỷ các OTP cũ chưa dùng.
        PasswordResetOtp::query()->where('account_id', $account->id)->whereNull('used_at')->delete();
        RateLimiter::clear($this->attemptsKey($account));

=======
    public const SEND_LIMIT = 3;

    public const SEND_WINDOW_MINUTES = 15;

    public const MAX_FAILED_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    public const SEND_SCHEDULED = 'scheduled';

    public const SEND_RATE_LIMITED = 'rate_limited';

    public const SEND_LOCKED = 'locked';

    public const SEND_FAILED = 'failed';

    public const RESET_SUCCESS = 'success';

    public const RESET_INVALID = 'invalid';

    public const RESET_SAME_PASSWORD = 'same_password';

    public function sendOtp(Account $account, bool $adminInitiated = false): string
    {
>>>>>>> 9cf1a1c00b3835dc8e14e26ba630e759a658e587
        $otp = (string) random_int(100000, 999999);
        $result = DB::transaction(function () use ($account, $adminInitiated, $otp): array {
            $lockedAccount = Account::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $limit = $this->lockOrCreateLimit((int) $lockedAccount->id);
            $now = now();

            if ($limit->locked_until !== null && $limit->locked_until->isFuture()) {
                return ['status' => self::SEND_LOCKED];
            }

            if ($limit->locked_until !== null) {
                $limit->locked_until = null;
                $limit->failed_attempts = 0;
            }

            if ($limit->send_window_started_at === null
                || $limit->send_window_started_at->copy()->addMinutes(self::SEND_WINDOW_MINUTES)->lte($now)) {
                $limit->send_window_started_at = $now;
                $limit->send_count = 0;
            }

            if (! $adminInitiated && $limit->send_count >= self::SEND_LIMIT) {
                $limit->save();

                return ['status' => self::SEND_RATE_LIMITED];
            }

            if (! $adminInitiated) {
                $limit->send_count++;
            }
            $limit->save();

            PasswordResetOtp::query()
                ->where('account_id', $lockedAccount->id)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            $otpRecord = PasswordResetOtp::query()->create([
                'account_id' => $lockedAccount->id,
                'otp_hash' => Hash::make($otp),
                'expires_at' => $now->copy()->addMinutes(self::TTL_MINUTES),
            ]);

            return [
                'status' => self::SEND_SCHEDULED,
                'otp_id' => $otpRecord->id,
                'account_id' => $lockedAccount->id,
            ];
        }, 3);

        if ($result['status'] !== self::SEND_SCHEDULED) {
            return $result['status'];
        }

        try {
            DeliverPasswordResetOtp::dispatch(
                (int) $result['account_id'],
                (int) $result['otp_id'],
                $otp,
            );
        } catch (Throwable $e) {
            PasswordResetOtp::query()
                ->whereKey($result['otp_id'])
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            Log::error('Password reset OTP email dispatch failed.', [
                'account_id' => $result['account_id'],
                'exception_type' => $e::class,
            ]);

            return self::SEND_FAILED;
        }

        return self::SEND_SCHEDULED;
    }

    public function resetPassword(string $email, string $otp, string $newPassword): string
    {
        $dummyOtpHash = $this->dummyOtpHash();
        $accountId = Account::query()
            ->whereRaw('LOWER(email) = ?', [strtolower($email)])
            ->value('id');

        if (! $accountId) {
            Hash::check($otp, $dummyOtpHash);

            return self::RESET_INVALID;
        }

        return DB::transaction(function () use ($accountId, $otp, $newPassword, $dummyOtpHash): string {
            $account = Account::query()->whereKey($accountId)->lockForUpdate()->first();

            if (! $account) {
                Hash::check($otp, $dummyOtpHash);

                return self::RESET_INVALID;
            }

            $limit = $this->lockOrCreateLimit((int) $account->id);
            $now = now();

            if ($limit->locked_until !== null && $limit->locked_until->isFuture()) {
                $this->invalidatePendingOtps((int) $account->id, $now);
                Hash::check($otp, $dummyOtpHash);

                return self::RESET_INVALID;
            }

            if ($limit->locked_until !== null) {
                $limit->locked_until = null;
                $limit->failed_attempts = 0;
                $limit->save();
            }

            $passwordResetOtp = PasswordResetOtp::query()
                ->where('account_id', $account->id)
                ->whereNull('used_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $passwordResetOtp) {
                Hash::check($otp, $dummyOtpHash);

                return self::RESET_INVALID;
            }

            if ($passwordResetOtp->expires_at->lte($now)) {
                $passwordResetOtp->used_at = $now;
                $passwordResetOtp->save();
                Hash::check($otp, $dummyOtpHash);

                return self::RESET_INVALID;
            }

            if (! Hash::check($otp, $passwordResetOtp->otp_hash)) {
                $limit->failed_attempts++;

                if ($limit->failed_attempts >= self::MAX_FAILED_ATTEMPTS) {
                    $limit->locked_until = $now->copy()->addMinutes(self::LOCK_MINUTES);
                    $this->invalidatePendingOtps((int) $account->id, $now);
                }

                $limit->save();

                return self::RESET_INVALID;
            }

            if (Hash::check($newPassword, $account->password_hash)) {
                return self::RESET_SAME_PASSWORD;
            }

            $consumed = PasswordResetOtp::query()
                ->whereKey($passwordResetOtp->id)
                ->whereNull('used_at')
                ->update(['used_at' => $now]);

            if ($consumed !== 1) {
                return self::RESET_INVALID;
            }

            $account->password_hash = Hash::make($newPassword);
            $account->save();
            $account->tokens()->delete();

            $limit->failed_attempts = 0;
            $limit->locked_until = null;
            $limit->save();

            return self::RESET_SUCCESS;
        }, 3);
    }

    private function dummyOtpHash(): string
    {
        return self::$dummyOtpHash ??= Hash::make('password-reset-timing-sentinel');
    }

    private function lockOrCreateLimit(int $accountId): PasswordResetLimit
    {
        $now = now();
        DB::table('password_reset_limits')->insertOrIgnore([
            'account_id' => $accountId,
            'send_count' => 0,
            'failed_attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return PasswordResetLimit::query()
            ->where('account_id', $accountId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function invalidatePendingOtps(int $accountId, $at): void
    {
        PasswordResetOtp::query()
            ->where('account_id', $accountId)
            ->whereNull('used_at')
            ->update(['used_at' => $at]);
    }

    /**
     * Ghi nhận một lần nhập sai mã. Đủ MAX_ATTEMPTS lần thì huỷ mã.
     *
     * @return bool true nếu mã vừa bị huỷ vì nhập sai quá nhiều lần
     */
    public function registerFailedAttempt(Account $account, PasswordResetOtp $otp): bool
    {
        $key = $this->attemptsKey($account);
        if (RateLimiter::hit($key, self::TTL_MINUTES * 60) < self::MAX_ATTEMPTS) {
            return false;
        }

        $otp->forceFill(['used_at' => now()])->save();
        RateLimiter::clear($key);

        return true;
    }

    public function clearAttempts(Account $account): void
    {
        RateLimiter::clear($this->attemptsKey($account));
    }

    private function attemptsKey(Account $account): string
    {
        return 'password-reset-otp:'.$account->id;
    }
}
