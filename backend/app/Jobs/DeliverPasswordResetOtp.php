<?php

namespace App\Jobs;

use App\Mail\PasswordResetOtpMail;
use App\Models\Account;
use App\Models\PasswordResetOtp;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class DeliverPasswordResetOtp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private string $encryptedOtp;

    public function __construct(
        public int $accountId,
        public int $otpId,
        string $otp,
    ) {
        $this->encryptedOtp = Crypt::encryptString($otp);
    }

    public function handle(): void
    {
        try {
            $account = Account::query()->find($this->accountId);
            $otpIsActive = PasswordResetOtp::query()
                ->whereKey($this->otpId)
                ->where('account_id', $this->accountId)
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->exists();

            if (! $account || ! $otpIsActive) {
                return;
            }

            Mail::to($account->email)->send(
                new PasswordResetOtpMail(Crypt::decryptString($this->encryptedOtp)),
            );
        } catch (Throwable $e) {
            PasswordResetOtp::query()
                ->whereKey($this->otpId)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            Log::error('Password reset OTP email delivery failed.', [
                'account_id' => $this->accountId,
                'exception_type' => $e::class,
            ]);
        }
    }
}
