<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\PasswordResetLimit;
use App\Models\PasswordResetOtp;
use App\Services\PasswordResetService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class PasswordResetOtpMySqlConcurrencyTest extends TestCase
{
    /** @var list<int> */
    private array $testAccountIds = [];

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

        foreach (['accounts', 'password_reset_otps', 'password_reset_limits'] as $table) {
            if (! Schema::connection('mysql')->hasTable($table)) {
                $this->markTestSkipped('Run the migrations against the isolated MySQL test database first.');
            }
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->testAccountIds as $accountId) {
            Account::query()->whereKey($accountId)->delete();
        }

        parent::tearDown();
    }

    public function test_two_mysql_workers_can_consume_the_same_otp_only_once(): void
    {
        $account = $this->account();
        $this->createOtp($account);
        $this->createLimit($account);

        $results = $this->runOverlappingRequests($account, [
            $this->resetPayload($account, '123456'),
            $this->resetPayload($account, '123456'),
        ]);

        $this->assertSame([200, 422], $this->statuses($results));
        $this->assertSame('Mã OTP không hợp lệ hoặc đã hết hạn.', $this->failedResponse($results)['body']['message']);
        $this->assertGreaterThanOrEqual(3, min(array_column($results, 'for_update_count')));
        $this->assertNotNull(PasswordResetOtp::query()->where('account_id', $account->id)->firstOrFail()->used_at);
        $this->assertTrue(Hash::check('NewPassword123', $account->fresh()->password_hash));

    }

    public function test_concurrent_mysql_sends_do_not_exceed_the_three_per_window_limit(): void
    {
        $account = $this->account();
        $this->createLimit($account, sendCount: PasswordResetService::SEND_LIMIT - 1);

        $results = $this->runOverlappingRequests($account, [
            ['path' => '/api/forgot-password', 'data' => ['email' => $account->email]],
            ['path' => '/api/forgot-password', 'data' => ['email' => $account->email]],
        ]);

        $this->assertSame([200, 200], $this->statuses($results));
        $this->assertSame($results[0]['body'], $results[1]['body']);
        $this->assertSame(PasswordResetService::SEND_LIMIT, (int) $account->passwordResetLimit()->value('send_count'));
        $this->assertSame(1, PasswordResetOtp::query()->where('account_id', $account->id)->whereNull('used_at')->count());
        $this->assertGreaterThanOrEqual(2, min(array_column($results, 'for_update_count')));

    }

    public function test_concurrent_wrong_codes_at_the_limit_lock_once_and_cancel_the_pending_otp(): void
    {
        $account = $this->account();
        $this->createOtp($account, expiresAt: now()->addMinutes(30));
        $this->createLimit($account, failedAttempts: PasswordResetService::MAX_FAILED_ATTEMPTS - 1);

        $results = $this->runOverlappingRequests($account, [
            $this->resetPayload($account, '654321'),
            $this->resetPayload($account, '654321'),
        ]);

        $this->assertSame([422, 422], $this->statuses($results));
        $this->assertSame($results[0]['body'], $results[1]['body']);
        $this->assertGreaterThanOrEqual(2, min(array_column($results, 'for_update_count')));
        $this->assertGreaterThanOrEqual(3, max(array_column($results, 'for_update_count')));

        $limit = $account->passwordResetLimit()->firstOrFail();
        $this->assertSame(PasswordResetService::MAX_FAILED_ATTEMPTS, $limit->failed_attempts);
        $this->assertTrue($limit->locked_until->isFuture());
        $this->assertNotNull(PasswordResetOtp::query()->where('account_id', $account->id)->firstOrFail()->used_at);

    }

    private function account(): Account
    {
        $account = Account::factory()->create([
            'email' => 'mysql-otp-'.Str::uuid().'@example.test',
            'password_hash' => Hash::make('OldPassword123'),
            'role' => Account::ROLE_CUSTOMER,
            'status' => Account::STATUS_ACTIVE,
        ]);
        $this->testAccountIds[] = (int) $account->id;

        return $account;
    }

    private function createOtp(Account $account, string $code = '123456', ?Carbon $expiresAt = null): PasswordResetOtp
    {
        return PasswordResetOtp::query()->create([
            'account_id' => $account->id,
            'otp_hash' => Hash::make($code),
            'expires_at' => $expiresAt ?? now()->addMinutes(PasswordResetService::TTL_MINUTES),
        ]);
    }

    private function createLimit(
        Account $account,
        int $sendCount = 0,
        int $failedAttempts = 0,
    ): PasswordResetLimit {
        return PasswordResetLimit::query()->create([
            'account_id' => $account->id,
            'send_count' => $sendCount,
            'send_window_started_at' => now(),
            'failed_attempts' => $failedAttempts,
        ]);
    }

    /** @return array<string, mixed> */
    private function resetPayload(Account $account, string $otp): array
    {
        return [
            'path' => '/api/reset-password',
            'data' => [
                'email' => $account->email,
                'otp' => $otp,
                'password' => 'NewPassword123',
                'password_confirmation' => 'NewPassword123',
            ],
        ];
    }

    /**
     * The parent holds the limit row lock until both independent PHP workers have started their requests.
     *
     * @param  list<array{path: string, data: array<string, string>}>  $requests
     * @return list<array{status: int, body: array<string, mixed>, for_update_count: int}>
     */
    private function runOverlappingRequests(Account $account, array $requests): array
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'otp-mysql-'.bin2hex(random_bytes(8));
        mkdir($directory);

        $connection = DB::connection('mysql');
        $processes = [];
        $blockedBeforeRelease = [];
        $transactionActive = false;
        try {
            $connection->beginTransaction();
            $transactionActive = true;
            $connection->table('password_reset_limits')
                ->where('account_id', $account->id)
                ->lockForUpdate()
                ->first();

            foreach ($requests as $index => $request) {
                $started = $directory.DIRECTORY_SEPARATOR.$index.'.started';
                $release = $directory.DIRECTORY_SEPARATOR.$index.'.release';
                $pipes = [];
                $process = proc_open(
                    [PHP_BINARY, __DIR__.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'password_reset_otp_worker.php', $started, $release],
                    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                    $pipes,
                    dirname(__DIR__, 2),
                    $this->workerEnvironment(),
                );

                $this->assertIsResource($process, 'Unable to start a MySQL concurrency worker.');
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
                $decoded = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);
                $this->assertIsArray($decoded['body']);
                $results[] = $decoded;
            }

            $this->assertSame([true, true], $blockedBeforeRelease, 'Both workers must remain blocked on the parent-held MySQL row lock.');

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

        $this->fail('MySQL concurrency workers did not reach the request barrier.');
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
            'BCRYPT_ROUNDS' => '4',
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
            'OTP_MYSQL_CONCURRENCY' => '1',
        ]);
    }

    /** @param list<array{status: int}> $results
     * @return list<int>
     */
    private function statuses(array $results): array
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        return $statuses;
    }

    /** @param list<array{status: int, body: array<string, mixed>}> $results
     * @return array{status: int, body: array<string, mixed>}
     */
    private function failedResponse(array $results): array
    {
        foreach ($results as $result) {
            if ($result['status'] !== 200) {
                return $result;
            }
        }

        $this->fail('Expected one OTP reset request to fail.');
    }
}
