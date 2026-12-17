<?php

namespace App\Console\Commands;

use App\Services\VoucherService;
use Illuminate\Console\Command;

class ReleaseExpiredVouchers extends Command
{
    protected $signature = 'vouchers:release-expired';

    protected $description = 'Nhả các lượt giữ voucher đã hết hạn';

    public function handle(VoucherService $vouchers): int
    {
        $released = $vouchers->releaseExpiredHolds();
        $this->info("Đã nhả {$released} lượt giữ voucher hết hạn.");

        return self::SUCCESS;
    }
}
