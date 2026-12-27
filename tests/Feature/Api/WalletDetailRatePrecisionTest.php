<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 明細匯率（1 單位帳本幣別 = rates 單位外幣）存取要保留足夠小數位。
 *
 * SQLite 不限制 decimal 的小數位，欄位精度本身由 WalletDetailRatesMigrationTest 檢查；
 * 要驗證真的存取，請以 DB_CONNECTION=mysql 執行本檔。
 */
class WalletDetailRatePrecisionTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private string $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $user = $this->createUser(1, 'roy');
        $this->createWallet(1, 1);
        $this->createWalletUser(10, 1, 1, true);
        $this->jwt = $this->userJwt($user);
    }

    /**
     * @return array<string, array{string, float}>
     */
    public static function rateProvider(): array
    {
        return [
            '台幣帳本記歐元' => ['EUR', 0.0283],
            '台幣帳本記美元' => ['USD', 0.0303],
            '台幣帳本記科威特第納爾' => ['KWD', 0.0094],
            '台幣帳本記日圓' => ['JPY', 4.91],
            '台幣帳本記韓元' => ['KRW', 40.36],
            '台幣帳本記越南盾' => ['VND', 786.94],
            '越南盾帳本記歐元' => ['EUR', 0.000036],
            '美元帳本記伊朗里亞爾（超過舊欄位上限）' => ['IRR', 2014582.42],
        ];
    }

    #[DataProvider('rateProvider')]
    public function test_rate_round_trips_exactly(string $unit, float $rate): void
    {
        $id = $this->store($unit, 200, $rate);

        $this->assertRate($rate, $id);
    }

    public function test_foreign_amount_converts_to_expected_twd(): void
    {
        $id = $this->store('GBP', 200, 0.0237);

        // 前端以 原幣金額／匯率 換算並無條件進位；0.02 會得到 10000
        $this->assertSame(8439, (int) ceil(200 / $this->detail($id)['rates']));
    }

    public function test_manual_rate_keeps_what_the_user_entered(): void
    {
        $id = $this->store('GBP', 200, 0.0237);

        // 使用者輸入「1 英鎊 = 42.5 台幣」，前端送出倒數
        $this->update($id, 'GBP', 200, 1 / 42.5);

        // 前端把匯率倒數四捨五入到 6 位小數顯示
        $this->assertSame(42.5, round(1 / $this->detail($id)['rates'], 6));
        $this->assertEqualsWithDelta(8500.0, 200 / $this->detail($id)['rates'], 0.0001);
    }

    public function test_legacy_two_decimal_rates_are_returned_unchanged(): void
    {
        foreach ([1 => '0.02', 2 => '4.91', 3 => '0.00', 4 => null] as $id => $rate) {
            DB::table('wallet_details')->insert([
                'id' => $id, 'wallet_id' => 1, 'title' => 't', 'value' => 200, 'unit' => 'GBP', 'date' => '2020-01-01',
                'rates' => $rate, 'splits' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->assertRate(0.02, 1);
        $this->assertRate(4.91, 2);
        $this->assertRate(0.0, 3);
        $this->assertNull($this->detail(4)['rates']);
    }

    public function test_omitting_rate_still_stores_null(): void
    {
        $id = $this->store('GBP', 200, null);

        $this->assertNull($this->detail($id)['rates']);
    }

    public function test_rate_beyond_column_range_is_rejected_with_422_not_500(): void
    {
        $this->withToken($this->jwt)
            ->postJson('/api/wallet/1/detail', $this->payload('IRR', 1, 1_000_000_000_000))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['rates']);
    }

    private function store(string $unit, float $value, ?float $rate): int
    {
        $this->withToken($this->jwt)
            ->postJson('/api/wallet/1/detail', $this->payload($unit, $value, $rate))
            ->assertOk()
            ->assertJsonPath('code', 200);

        return (int) DB::table('wallet_details')->max('id');
    }

    private function update(int $id, string $unit, float $value, ?float $rate): void
    {
        $this->withToken($this->jwt)
            ->putJson('/api/wallet/1/detail/'.$id, $this->payload($unit, $value, $rate))
            ->assertOk()
            ->assertJsonPath('code', 200);
    }

    /**
     * 清單與單筆兩支 API 都要回傳 JSON 數字（舊前端依賴），且值相同。
     */
    private function assertRate(float $expected, int $id): void
    {
        $show = $this->showResponse($id)->json('data.wallet.wallet_detail.rates');

        $this->assertIsNotString($show);
        $this->assertIsNotString($this->detail($id)['rates']);
        $this->assertEquals($expected, $show);
        $this->assertEquals($expected, $this->detail($id)['rates']);
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(int $id): array
    {
        $details = $this->withToken($this->jwt)->getJson('/api/wallet/1/detail')->assertOk()->json('data.wallet.details');

        return collect($details)->firstWhere('id', $id);
    }

    private function showResponse(int $id): TestResponse
    {
        return $this->withToken($this->jwt)->getJson('/api/wallet/1/detail/'.$id)->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(string $unit, float $value, ?float $rate): array
    {
        $payload = [
            'type' => WalletDetailType::GENERAL_EXPENSE->value,
            'symbol_operation_type_id' => SymbolOperationType::DECREMENT->value,
            'payment_wallet_user_id' => 10,
            'title' => '測試項目',
            'value' => $value,
            'unit' => $unit,
            'select_all' => true,
            'date' => '2020-01-01',
        ];

        return $rate === null ? $payload : [...$payload, 'rates' => $rate];
    }
}
