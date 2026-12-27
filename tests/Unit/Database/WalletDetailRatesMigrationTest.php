<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * wallet_details.rates 由 decimal(8,2) 加大為 decimal(24,12)。
 */
class WalletDetailRatesMigrationTest extends TestCase
{
    use BuildsAuthFixtures;
    use DatabaseMigrations;

    protected function tearDown(): void
    {
        // DatabaseMigrations 結束時會 rollback 全部 migration，先清掉會被 down() 拒絕的資料
        DB::table('wallet_details')->delete();

        parent::tearDown();
    }

    /**
     * SQLite 不記錄 decimal 位數，改檢查 migration 對 MySQL 產生的語句（pretend 不會連線）。
     */
    public function test_mysql_column_is_widened_and_stays_nullable(): void
    {
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('mysql');

        try {
            $queries = DB::connection('mysql')->pretend(fn () => $this->migration()->up());
        } finally {
            DB::setDefaultConnection($default);
        }

        $this->assertCount(1, $queries);
        $this->assertStringContainsString("modify `rates` decimal(24, 12) null comment 'unit rates'", $queries[0]['query']);
    }

    public function test_down_and_up_keep_two_decimal_and_null_rates(): void
    {
        $this->insertDetails(['0.03', '4.91', null]);

        $this->migration()->down();
        $this->assertRates([0.03, 4.91, null]);

        $this->migration()->up();
        $this->assertRates([0.03, 4.91, null]);
        $this->assertTrue(Schema::hasIndex('wallet_details', ['wallet_id', 'deleted_at']));
    }

    public function test_down_refuses_to_destroy_precise_rates(): void
    {
        $this->insertDetails(['0.0283', '4.91']);

        try {
            $this->migration()->down();
            $this->fail('應拒絕縮小欄位');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 筆', $e->getMessage());
        }

        $this->assertRates([0.0283, 4.91]);
    }

    public function test_down_refuses_when_rate_exceeds_old_range(): void
    {
        $this->insertDetails(['2014582.42']);

        $this->expectException(RuntimeException::class);
        $this->migration()->down();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_27_000000_widen_rates_on_wallet_details_table.php');
    }

    /**
     * @param  array<int, string|null>  $rates
     */
    private function insertDetails(array $rates): void
    {
        $this->createUser(1, 'roy');
        $this->createWallet(1, 1);

        foreach ($rates as $index => $rate) {
            DB::table('wallet_details')->insert([
                'id' => $index + 1, 'wallet_id' => 1, 'title' => 't', 'value' => 1, 'rates' => $rate, 'splits' => '[]',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /**
     * @param  array<int, float|null>  $expected
     */
    private function assertRates(array $expected): void
    {
        $actual = DB::table('wallet_details')->orderBy('id')->pluck('rates')
            ->map(static fn ($rate): ?float => $rate === null ? null : (float) $rate)
            ->all();

        $this->assertSame($expected, $actual);
    }
}
