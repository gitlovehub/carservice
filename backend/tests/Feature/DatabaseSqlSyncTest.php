<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DatabaseSqlSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_sql_records_every_migration_file(): void
    {
        $sql = file_get_contents(base_path('../Database.sql'));
        $this->assertIsString($sql);

        $migrationFiles = collect(glob(database_path('migrations/*.php')) ?: [])
            ->map(fn (string $path): string => basename($path, '.php'))
            ->sort()
            ->values()
            ->all();

        $this->assertNotEmpty($migrationFiles);

        preg_match_all('/INSERT INTO `migrations`[^;]*VALUES\s*\([^,]+,\s*\'([^\']+)\'/i', $sql, $matches);
        $recordedMigrations = collect($matches[1] ?? [])->sort()->values()->all();

        $this->assertSame($migrationFiles, $recordedMigrations, 'Database.sql phải chứa đầy đủ và khớp danh sách các file trong backend/database/migrations.');
    }

    public function test_database_sql_contains_all_migrated_tables_and_columns(): void
    {
        $sql = file_get_contents(base_path('../Database.sql'));
        $this->assertIsString($sql);

        $tables = collect(Schema::getTableListing(schema: null, schemaQualified: false))
            ->reject(fn (string $table): bool => $table === 'sqlite_sequence')
            ->values();

        foreach (['media_attachments', 'part_requests', 'work_item_assignments', 'password_reset_limits', 'vouchers', 'voucher_redemptions', 'migrations'] as $requiredTable) {
            $this->assertTrue($tables->contains($requiredTable), "Thiếu bảng {$requiredTable} sau khi migrate.");
        }

        foreach ($tables as $table) {
            $pattern = '/CREATE TABLE `'.preg_quote($table, '/').'`\s*\((.*?)\)\s*ENGINE=/s';
            $this->assertSame(1, preg_match($pattern, $sql, $tableMatch), "Database.sql thiếu định nghĩa CREATE TABLE `{$table}`.");
            $definition = $tableMatch[1];

            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertMatchesRegularExpression(
                    '/^\s*`'.preg_quote($column, '/').'`\s+/m',
                    $definition,
                    "Bảng `{$table}` trong Database.sql thiếu cột `{$column}`."
                );
            }
        }

        $this->assertGreaterThan(0, DB::table('migrations')->count());
    }
}
