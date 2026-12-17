<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RepairOrder;
use App\Models\Service;
use App\Models\Vehicle;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class VoucherMySqlConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $voucherIds = [];

    /** @var list<int> */
    private array $repairOrderIds = [];

    /** @var list<int> */
    private array $accountIds = [];

    /** @var list<int> */
    private array $customerIds = [];

    /** @var list<int> */
    private array $vehicleIds = [];

    /** @var list<int> */
    private array $serviceIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        $database = (string) config('database.connections.mysql.database');
        if (env('OTP_MYSQL_CONCURRENCY') !== '1'
            || config('database.default') !== 'mysql'
            || ! str_ends_with($database, '_otp_test')) {
            $this->markTestSkipped('Set OTP_MYSQL_CONCURRENCY=1 and use a dedicated database ending in _otp_test.');
        }

        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is required to start independent MySQL request workers.');
        }

        try {
            DB::connection('mysql')->getPdo();
        } catch (\Throwable) {
            $this->markTestSkipped('The configured MySQL test database is unavailable.');
        }

        foreach (['vouchers', 'voucher_redemptions', 'quotations', 'repair_orders'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                $this->markTestSkipped('Run the migrations against the isolated MySQL test database first.');
            }
        }
    }

    protected function tearDown(): void
    {
        if ($this->repairOrderIds !== []) {
            VoucherRedemption::query()
                ->whereIn('quotation_id', Quotation::query()->whereIn('repair_order_id', $this->repairOrderIds)->pluck('id'))
                ->delete();
            QuotationItem::query()
                ->whereIn('quotation_id', Quotation::query()->whereIn('repair_order_id', $this->repairOrderIds)->pluck('id'))
                ->delete();
            Quotation::query()->whereIn('repair_order_id', $this->repairOrderIds)->delete();
            RepairOrder::query()->whereIn('id', $this->repairOrderIds)->delete();
        }
        if ($this->voucherIds !== []) {
            Voucher::query()->whereIn('id', $this->voucherIds)->delete();
        }
        if ($this->vehicleIds !== []) {
            Vehicle::query()->whereIn('id', $this->vehicleIds)->forceDelete();
        }
        if ($this->customerIds !== []) {
            Customer::query()->whereIn('id', $this->customerIds)->forceDelete();
        }
        if ($this->serviceIds !== []) {
            Service::query()->whereIn('id', $this->serviceIds)->delete();
        }
        if ($this->accountIds !== []) {
            DB::table('personal_access_tokens')
                ->where('tokenable_type', Account::class)
                ->whereIn('tokenable_id', $this->accountIds)
                ->delete();
            Employee::query()->whereIn('account_id', $this->accountIds)->delete();
            Account::query()->whereIn('id', $this->accountIds)->delete();
        }

        parent::tearDown();
    }

    public function test_concurrent_sends_with_one_remaining_voucher_slot_never_exceed_usage_limit(): void
    {
        $advisor = Account::factory()->advisor()->create();
        $this->accountIds[] = (int) $advisor->id;
        $employee = Employee::factory()->create(['account_id' => $advisor->id]);

        $service = Service::query()->create([
            'name' => 'Bảo dưỡng nhanh '.Str::random(6),
            'category' => 'Bảo dưỡng định kỳ',
            'base_price' => 500000,
            'estimated_minutes' => 30,
            'status' => 'ACTIVE',
        ]);
        $this->serviceIds[] = (int) $service->id;

        $voucher = Voucher::query()->create([
            'code' => 'MYSQL-'.strtoupper(Str::random(8)),
            'name' => 'Voucher 1 lượt cuối',
            'discount_type' => Voucher::FIXED,
            'discount_value' => 100000,
            'min_order_amount' => 0,
            'usage_limit' => 2,
            'status' => Voucher::ACTIVE,
        ]);
        $this->voucherIds[] = (int) $voucher->id;

        // 1 lượt đã tiêu thụ sẵn -> chỉ còn đúng 1 lượt khả dụng.
        $existingQuotation = $this->createDraftQuotation($employee, $service, $voucher);
        $existingQuotation->update(['status' => Quotation::APPROVED]);
        VoucherRedemption::query()->create([
            'voucher_id' => $voucher->id,
            'quotation_id' => $existingQuotation->id,
            'status' => VoucherRedemption::CONSUMED,
            'held_at' => now()->subMinute(),
            'consumed_at' => now(),
        ]);

        $firstDraft = $this->createDraftQuotation($employee, $service, $voucher);
        $secondDraft = $this->createDraftQuotation($employee, $service, $voucher);
        $token = $advisor->createToken('voucher-mysql-concurrency')->plainTextToken;

        $results = $this->runOverlappingSends($voucher, [
            ['path' => "/api/quotations/{$firstDraft->id}/send", 'token' => $token],
            ['path' => "/api/quotations/{$secondDraft->id}/send", 'token' => $token],
        ]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([200, 422], $statuses);
        $this->assertGreaterThanOrEqual(3, min(array_column($results, 'for_update_count')));

        $activeOccupancy = VoucherRedemption::query()
            ->where('voucher_id', $voucher->id)
            ->whereIn('status', [VoucherRedemption::HELD, VoucherRedemption::CONSUMED])
            ->count();
        $this->assertSame(2, $activeOccupancy);

        $sentCount = Quotation::query()
            ->whereIn('id', [$firstDraft->id, $secondDraft->id])
            ->where('status', Quotation::SENT)
            ->count();
        $draftCount = Quotation::query()
            ->whereIn('id', [$firstDraft->id, $secondDraft->id])
            ->where('status', Quotation::DRAFT)
            ->count();
        $this->assertSame(1, $sentCount);
        $this->assertSame(1, $draftCount);
    }

    private function createDraftQuotation(Employee $employee, Service $service, Voucher $voucher): Quotation
    {
        $customer = Customer::factory()->create();
        $this->customerIds[] = (int) $customer->id;
        $vehicle = Vehicle::factory()->create(['customer_id' => $customer->id]);
        $this->vehicleIds[] = (int) $vehicle->id;

        $repairOrder = RepairOrder::query()->create([
            'repair_order_code' => 'RO-'.strtoupper(Str::random(10)),
            'customer_id' => $customer->id,
            'vehicle_id' => $vehicle->id,
            'advisor_id' => $employee->id,
            'status' => RepairOrder::QUOTING,
            'received_at' => now(),
        ]);
        $this->repairOrderIds[] = (int) $repairOrder->id;

        $quotation = Quotation::query()->create([
            'quotation_code' => 'QT-'.strtoupper(Str::random(10)),
            'repair_order_id' => $repairOrder->id,
            'advisor_id' => $employee->id,
            'version' => 1,
            'type' => Quotation::TYPE_INITIAL,
            'voucher_id' => $voucher->id,
            'subtotal' => 500000,
            'discount_amount' => 100000,
            'total_amount' => 400000,
            'status' => Quotation::DRAFT,
        ]);

        QuotationItem::query()->create([
            'quotation_id' => $quotation->id,
            'item_type' => 'SERVICE',
            'service_id' => $service->id,
            'description' => $service->name,
            'quantity' => 1,
            'unit_price' => 500000,
            'amount' => 500000,
        ]);

        return $quotation;
    }

    /**
     * @param  list<array{path: string, token: string}>  $requests
     * @return list<array{status: int, body: array<string, mixed>, for_update_count: int}>
     */
    private function runOverlappingSends(Voucher $voucher, array $requests): array
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'voucher-mysql-'.bin2hex(random_bytes(8));
        mkdir($directory);

        $connection = DB::connection('mysql');
        $processes = [];
        $blockedBeforeRelease = [];
        $transactionActive = false;

        try {
            $connection->beginTransaction();
            $transactionActive = true;
            $connection->table('vouchers')->where('id', $voucher->id)->lockForUpdate()->first();

            foreach ($requests as $index => $request) {
                $started = $directory.DIRECTORY_SEPARATOR.$index.'.started';
                $release = $directory.DIRECTORY_SEPARATOR.$index.'.release';
                $pipes = [];
                $process = proc_open(
                    [PHP_BINARY, __DIR__.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'voucher_hold_worker.php', $started, $release],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    dirname(__DIR__, 2),
                    $this->workerEnvironment(),
                );

                $this->assertIsResource($process, 'Unable to start a voucher MySQL concurrency worker.');
                fwrite($pipes[0], json_encode($request, JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes, 'started' => $started, 'release' => $release];
            }

            $this->waitForMarkers(array_column($processes, 'started'));
            foreach ($processes as $worker) {
                touch($worker['release']);
            }
            $this->waitForMarkers(array_map(fn (array $worker): string => $worker['started'].'.request', $processes));
            usleep(250_000);
            foreach ($processes as $worker) {
                $blockedBeforeRelease[] = proc_get_status($worker['process'])['running'];
            }

            $connection->commit();
            $transactionActive = false;

            $results = [];
            foreach ($processes as $worker) {
                $stdout = stream_get_contents($worker['pipes'][1]);
                $stderr = stream_get_contents($worker['pipes'][2]);
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                $exitCode = proc_close($worker['process']);

                $this->assertSame(0, $exitCode, 'Worker failed: '.$stderr);
                $decoded = json_decode(trim($stdout), true);
                $this->assertIsArray($decoded, 'Invalid worker JSON output: '.$stdout.' | STDERR: '.$stderr);
                $this->assertIsArray($decoded['body']);
                $results[] = $decoded;
            }

            $this->assertSame([true, true], $blockedBeforeRelease, 'Both workers must wait on the parent-held MySQL voucher row lock.');

            return $results;
        } finally {
            foreach ($processes as $worker) {
                touch($worker['release']);
            }
            if ($transactionActive && $connection->transactionLevel() > 0) {
                $connection->commit();
            }
            foreach ($processes as $worker) {
                if (is_resource($worker['process'])) {
                    if (proc_get_status($worker['process'])['running']) {
                        proc_terminate($worker['process']);
                    }
                    foreach ($worker['pipes'] as $pipe) {
                        if (is_resource($pipe)) {
                            fclose($pipe);
                        }
                    }
                    proc_close($worker['process']);
                }
                foreach ([$worker['started'], $worker['started'].'.request', $worker['release']] as $marker) {
                    if (is_file($marker)) {
                        unlink($marker);
                    }
                }
            }
            rmdir($directory);
        }
    }

    /** @param list<string> $markers */
    private function waitForMarkers(array $markers): void
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline) {
            if (count(array_filter($markers, 'is_file')) === count($markers)) {
                return;
            }
            usleep(20_000);
        }

        $this->fail('Voucher MySQL concurrency workers did not reach the request barrier.');
    }

    /** @return array<string, string> */
    private function workerEnvironment(): array
    {
        $environment = getenv();
        $environment = is_array($environment) ? $environment : [];
        $mysql = config('database.connections.mysql');

        return array_replace($environment, [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_URL' => '',
            'DB_HOST' => (string) $mysql['host'],
            'DB_PORT' => (string) $mysql['port'],
            'DB_DATABASE' => (string) $mysql['database'],
            'DB_USERNAME' => (string) $mysql['username'],
            'DB_PASSWORD' => (string) $mysql['password'],
            'DB_SOCKET' => (string) ($mysql['unix_socket'] ?? ''),
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'BROADCAST_CONNECTION' => 'null',
            'OTP_MYSQL_CONCURRENCY' => '1',
        ]);
    }
}
