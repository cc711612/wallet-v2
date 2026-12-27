<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Services\WalletCurrencyConverter;
use App\Domain\Wallet\Services\WalletService;
use App\Infrastructure\Persistence\Eloquent\Repositories\LineWebhookJobRepository;
use App\Jobs\NotificationFCM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsLedgerDetails;
use Tests\TestCase;

/**
 * 不同幣別的明細要先換算成帳本幣別才能相加，且結果要與前端畫面相同。
 */
class MultiCurrencyAmountsTest extends TestCase
{
    use BuildsLedgerDetails;
    use RefreshDatabase;

    private const TWD_RATES = ['TWD' => 1, 'JPY' => 4.76, 'USD' => 0.0303, 'GBP' => 0.0237];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Taipei'));
    }

    /**
     * currency-parity.json 的 expected 是同一組資料交給前端 AccountService 實際算出來的，不是手寫的。
     *
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function frontendLedgers(): iterable
    {
        foreach (json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/currency-parity.json'), true) as $ledger) {
            yield $ledger['name'] => [$ledger];
        }
    }

    /**
     * @param  array<string, mixed>  $ledger
     */
    #[DataProvider('frontendLedgers')]
    public function test_amounts_match_frontend(array $ledger): void
    {
        $this->createLedger($ledger['unit'], $ledger['decimalPlaces'], $ledger['members']);
        $this->fakeCurrentRates($ledger['rates']);
        foreach ($ledger['details'] as $detail) {
            $this->addDetail($detail['id'], $detail['value'], $detail['unit'], [
                'type' => $detail['type'],
                'symbol_operation_type_id' => $detail['symbol_operation_type_id'],
                'payment_wallet_user_id' => $detail['payment_user_id'],
                'select_all' => (int) $detail['select_all'],
                'rates' => $detail['rates'],
                'splits' => json_encode($detail['splits']),
                'users' => $detail['users'],
            ]);
        }

        $details = WalletDetailEntity::query()->orderBy('id')->get();
        $amounts = app(WalletCurrencyConverter::class)->amounts(WalletEntity::query()->findOrFail(1), $details);
        $this->assertEquals($ledger['expected']['amounts'], $details->map($amounts->amountOf(...))->all());

        $summary = (array) app(LineWebhookJobRepository::class)->getWalletCalculateSummary(1);
        $this->assertEquals(array_values($ledger['expected']['member_cost']), array_column($summary['members'], 'payment_total'));

        $public = app(WalletService::class)->calculation(1)['wallet']['total']['public'];
        $this->assertEqualsWithDelta($ledger['expected']['public_balance'], $public['income'] - $public['expenses'], 1e-6);

        // 公費收入扣掉訊息的「公費總支出金額」= 前端結算視窗的「目前公費餘額」
        $this->assertEqualsWithDelta($ledger['expected']['after_public_cost'], $public['income'] - $summary['public_expense_total'], 1e-6);

        // 首頁「公費金額」= 列表 API 的 income - expenses
        $total = $this->detailListTotal();
        $this->assertSame(['income', 'expenses'], array_keys($total));
        $balance = round($total['income'] - $total['expenses'], 6);
        $this->assertEquals(round($ledger['expected']['public_balance'], 6), $balance);

        // 公費檢查與首頁一致：剛好花完可以，多一個最小單位不行
        if ($balance > 0) {
            $this->storePublicExpense($balance + 10 ** -$ledger['decimalPlaces'], $ledger['unit'])->assertJsonPath('code', 400);
            $this->storePublicExpense($balance, $ledger['unit'])->assertJsonPath('code', 200);
            $after = $this->detailListTotal();
            $this->assertEqualsWithDelta(0, $after['income'] - $after['expenses'], 1e-6);
        }
    }

    public function test_settlement_messages_convert_foreign_amounts(): void
    {
        $this->createLedger('TWD', 0, [10, 20], '2026.12');
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addMixedDetails();

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 631',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 9439',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 500',
            '總支出金額: 10570',
            '--- 帳本明細分析 ---',
            '支出筆數: 4',
            '平均每筆支出: 2642.5',
            '近 30 天支出: 10570',
            '最高支出分類: 未分類 / 10570',
            '最高代墊成員: member-10 / 9439',
            '最大單筆: detail-2 / 8439 / 2026-12-20',
            '以上金額已換算為 TWD',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->lineSettlementMessage());

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 631',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 9439',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 500',
            '總支出金額: 10570',
            '以上金額已換算為 TWD',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->monthlySettlementMessage());
    }

    public function test_missing_rate_is_listed_separately_and_message_is_still_sent(): void
    {
        $this->createLedger('TWD', 0, [10, 20], '2026.12');
        $this->fakeCurrentRates(null);
        $this->addMixedDetails();
        // 有存匯率的不受影響
        $this->addDetail(5, 480, 'JPY', ['rates' => 4.8, 'payment_wallet_user_id' => 20]);

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 0 + JPY 3000',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 1000 + GBP 200',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 600',
            '總支出金額: 1600 + JPY 3000 + GBP 200',
            '--- 帳本明細分析 ---',
            '支出筆數: 5',
            '平均每筆支出: 533.33',
            '近 30 天支出: 1600 + GBP 200 + JPY 3000',
            '最高支出分類: 未分類 / 1600',
            '最高代墊成員: member-10 / 1000',
            '最大單筆: detail-1 / 1000 / 2026-12-20',
            '其餘金額已換算為 TWD',
            '查不到匯率、以原幣分開列出: GBP、JPY',
            '平均與排行未計入上述幣別',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->lineSettlementMessage());

        $monthly = $this->monthlySettlementMessage();
        $this->assertStringContainsString('總支出金額: 1600 + JPY 3000 + GBP 200', $monthly);
        $this->assertStringContainsString('查不到匯率、以原幣分開列出: JPY、GBP', $monthly);

        $total = app(WalletService::class)->calculation(1)['wallet']['total'];
        $this->assertEquals(1600, $total['expenses']);
        $this->assertEquals([
            'GBP' => ['income' => 0, 'expenses' => 200],
            'JPY' => ['income' => 0, 'expenses' => 3000],
        ], $total['unconverted']);
        $this->artisan('wallet:settlement', ['wallet_id' => 1])->expectsOutputToContain('unconverted GBP')->assertSuccessful();
    }

    public function test_personal_detail_without_rate_is_not_exposed_in_line_message(): void
    {
        $this->createLedger('TWD', 0, [10, 20], '2026.12');
        $this->fakeCurrentRates(null);
        $this->addDetail(1, 1000, 'TWD');
        $this->addDetail(2, 77, 'GBP', ['is_personal' => 1, 'payment_wallet_user_id' => 20, 'users' => [20], 'created_by' => 20]);

        $message = $this->lineSettlementMessage();
        $this->assertStringNotContainsString('77', $message);
        $this->assertStringNotContainsString('GBP', $message);
        $this->assertStringContainsString('總支出金額: 1000', $message);
        $this->assertStringContainsString('部分個人明細查不到匯率，未計入', $message);
    }

    public function test_calculation_does_not_reveal_personal_detail_without_rate(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        DB::table('wallet_users')->where('id', 20)->update(['user_id' => $this->createUser(2, 'other')['id']]);
        $this->fakeCurrentRates(null);
        $this->addDetail(1, 1000, 'TWD');
        $this->addDetail(2, 77, 'GBP', ['is_personal' => 1, 'payment_wallet_user_id' => 20, 'users' => [20], 'created_by' => 20]);
        $this->addDetail(3, 66, 'JPY', ['type' => 1, 'is_personal' => 1, 'payment_wallet_user_id' => null, 'users' => [20], 'created_by' => 20]);
        $this->addDetail(4, 5, 'GBP');

        $response = $this->withToken($this->ownerJwt())->postJson('/api/wallet/1/calculation')->assertOk();

        // 公開明細照常列出；個人明細只說明有未計入，不出現幣別與金額
        $this->assertEquals([
            'public' => ['income' => 0, 'expenses' => 0, 'personal_unconverted' => true],
            'income' => 0,
            'expenses' => 1000,
            'unconverted' => ['GBP' => ['income' => 0, 'expenses' => 5]],
            'personal_unconverted' => true,
        ], $response->json('data.wallet.total'));
        $this->assertStringNotContainsString('JPY', (string) $response->getContent());

        $this->assertEquals(['income' => 0, 'expenses' => 0], $this->detailListTotal());

        $this->artisan('wallet:settlement', ['wallet_id' => 1])
            ->expectsOutputToContain('personal_unconverted')
            ->doesntExpectOutputToContain('JPY')
            ->assertSuccessful();
    }

    public function test_zero_rate_is_treated_as_missing(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(['TWD' => 1, 'GBP' => 0]);
        $this->addPublicIncome(1, 200, 'GBP');

        $this->assertEquals(
            ['income' => 0, 'expenses' => 0, 'unconverted' => ['GBP' => ['income' => 200, 'expenses' => 0]]],
            $this->detailListTotal()
        );
    }

    /**
     * 存下的匯率一律照用，與當天匯率不同時也不改用當天匯率。
     */
    #[DataProvider('storedRates')]
    public function test_stored_rate_is_used_as_is(float $rate, int $expected): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(['TWD' => 1, 'HKD' => 0.2437]);
        $this->addPublicIncome(1, 100, 'HKD');
        DB::table('wallet_details')->where('id', 1)->update(['rates' => $rate]);

        $this->assertEquals($expected, $this->detailListTotal()['income']);
        $this->assertEquals($expected, app(WalletService::class)->calculation(1)['wallet']['total']['public']['income']);
        $this->storePublicExpense($expected + 1, 'TWD')->assertJsonPath('code', 400);
        $this->storePublicExpense($expected, 'TWD')->assertJsonPath('code', 200);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: float, 1: int}>
     */
    public static function storedRates(): array
    {
        return ['四分之一' => [0.25, 400], '二分之一' => [0.5, 200], '多位小數' => [0.244140625, 410], '大於一' => [1.25, 80]];
    }

    /**
     * 公費明細沒有指定分攤成員時視為全帳本；全員都有指定金額就由指定總和反推，不用當天匯率。
     */
    public function test_public_detail_specified_for_every_member_uses_implied_rate(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addPublicIncome(1, 200, 'GBP');
        DB::table('wallet_details')->where('id', 1)->update(['splits' => json_encode([
            ['user_id' => 10, 'value' => 4000],
            ['user_id' => 20, 'value' => 4000],
        ])]);

        $this->assertEquals(8000, $this->detailListTotal()['income']);
        $this->assertEquals(8000, app(WalletService::class)->calculation(1)['wallet']['total']['public']['income']);
        $this->storePublicExpense(8001, 'TWD')->assertJsonPath('code', 400);
        $this->storePublicExpense(8000, 'TWD')->assertJsonPath('code', 200);
    }

    /**
     * 每個成員看到的公費金額要相同，不受自己的個人明細影響。
     */
    public function test_public_total_does_not_depend_on_own_personal_foreign_detail(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addPublicIncome(1, 100.5, 'TWD');
        $this->addDetail(2, 200, 'GBP', ['is_personal' => 1, 'users' => [10]]);

        $this->assertEquals(100.5, $this->detailListTotal()['income']);
        $this->storePublicExpense(100.6, 'TWD')->assertJsonPath('code', 400);
        $this->storePublicExpense(100.5, 'TWD')->assertJsonPath('code', 200);
    }

    public function test_calculation_rounds_public_subtotal_like_whole_ledger_and_loads_rates_once(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(null);
        $this->addDetail(1, 100.5, 'TWD', ['type' => 1, 'payment_wallet_user_id' => null]);
        $this->addDetail(2, 200, 'GBP');
        $this->addDetail(3, 10, 'GBP', ['type' => 1, 'payment_wallet_user_id' => null]);

        $this->assertEquals(101, app(WalletService::class)->calculation(1)['wallet']['total']['public']['expenses']);
        Http::assertSentCount(1);
    }

    public function test_decimal_places_are_capped_when_converting(): void
    {
        $this->createLedger('TWD', 60, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addMixedDetails();

        $this->assertStringContainsString('總支出金額: ', $this->lineSettlementMessage());
    }

    public function test_calculation_api_keeps_field_names_and_types(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addMixedDetails();

        $this->assertSame(
            ['public' => ['income' => 0.0, 'expenses' => 631.0], 'income' => 0.0, 'expenses' => 10570.0],
            app(WalletService::class)->calculation(1)['wallet']['total']
        );
    }

    public function test_detail_list_total_is_converted_to_ledger_currency(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addPublicIncome(1, 200, 'GBP');
        $this->addPublicIncome(2, 1000, 'TWD');
        $this->addDetail(3, 3000, 'JPY', ['type' => 1, 'payment_wallet_user_id' => null]);
        // 不是公費的明細不計入
        $this->addDetail(4, 500, 'GBP');

        $this->assertEquals(['income' => 9439, 'expenses' => 631], $this->detailListTotal());
    }

    public function test_detail_list_without_rate_excludes_and_reports_the_currency(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(null);
        $this->addPublicIncome(1, 200, 'GBP');
        $this->addPublicIncome(2, 1000, 'TWD');
        $this->addPublicIncome(3, 480, 'JPY');
        DB::table('wallet_details')->where('id', 3)->update(['rates' => 4.8]);

        $expected = ['income' => 1100, 'expenses' => 0, 'unconverted' => ['GBP' => ['income' => 200, 'expenses' => 0]]];
        $this->assertEquals($expected, $this->detailListTotal());

        // 匯率服務故障時，一分鐘內不重複等待
        $this->assertEquals($expected, $this->detailListTotal());
        Http::assertSentCount(1);

        // 恢復後自動改回換算金額
        $this->travel(61)->seconds();
        Http::swap(new Factory);
        Http::fake(['rates.test/*' => Http::response(['rates' => self::TWD_RATES])]);
        $this->assertEquals(['income' => 9539, 'expenses' => 0], $this->detailListTotal());
    }

    public function test_detail_list_only_loads_rates_when_public_fund_needs_them(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addPublicIncome(1, 1000, 'TWD');
        $this->addDetail(2, 200, 'GBP');
        $this->addDetail(3, 480, 'JPY', ['type' => 1, 'payment_wallet_user_id' => null, 'rates' => 4.8]);

        $this->assertEquals(['income' => 1000, 'expenses' => 100], $this->detailListTotal());
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: float|int, 1: string, 2: float|int, 3: string, 4: bool}>
     */
    public static function publicExpenses(): array
    {
        return [
            '100 英鎊約 4220 元，花 4000 元足夠' => [100, 'GBP', 4000, 'TWD', true],
            '100 英鎊約 4220 元，花 5000 元不夠' => [100, 'GBP', 5000, 'TWD', false],
            '8000 元付不了 200 英鎊（8439 元）' => [8000, 'TWD', 200, 'GBP', false],
            '2000 元付得起 5000 日圓（1051 元）' => [2000, 'TWD', 5000, 'JPY', true],
        ];
    }

    #[DataProvider('publicExpenses')]
    public function test_public_balance_guard_converts_currencies(float|int $income, string $incomeUnit, float|int $expense, string $expenseUnit, bool $allowed): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(self::TWD_RATES);
        $this->addPublicIncome(1, $income, $incomeUnit);

        $response = $this->storePublicExpense($expense, $expenseUnit)->assertJsonPath('code', $allowed ? 200 : 400);
        if (! $allowed) {
            $response->assertJsonPath('message', '公費結算金額不得為負數');
        }
    }

    public function test_public_balance_guard_without_rate_only_allows_what_is_certain(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        $this->fakeCurrentRates(null);
        $this->addPublicIncome(1, 100, 'GBP');
        $this->addPublicIncome(2, 1000, 'TWD');

        $this->storePublicExpense(80, 'GBP')->assertJsonPath('code', 200);
        $this->storePublicExpense(1000, 'TWD')->assertJsonPath('code', 200);
        $this->storePublicExpense(1, 'TWD')
            ->assertJsonPath('code', 400)
            ->assertJsonPath('message', '查不到匯率，無法確認公費餘額，請稍後再試');
    }

    public function test_public_balance_guard_allows_spending_exactly_to_zero_with_decimals(): void
    {
        $this->createLedger('TWD', 2, [10, 20]);
        Http::fake();
        $this->addPublicIncome(1, 0.3, 'TWD');

        foreach ([0.1, 0.1, 0.1] as $value) {
            $this->storePublicExpense($value, 'TWD')->assertJsonPath('code', 200);
        }
        $this->storePublicExpense(0.01, 'TWD')->assertJsonPath('code', 400);
        Http::assertNotSent(static fn ($request): bool => str_contains($request->url(), 'rates.test'));
    }

    public function test_new_detail_push_shows_foreign_currency_with_decimals(): void
    {
        $this->createLedger('TWD', 0, [10, 20]);
        Bus::fake([NotificationFCM::class]);
        WalletDetailEntity::query()->create([
            'wallet_id' => 1, 'type' => 2, 'symbol_operation_type_id' => 2, 'title' => '測試項目', 'value' => 1250.5,
            'select_all' => false, 'is_personal' => false, 'unit' => 'GBP', 'date' => '2026-12-20', 'splits' => [],
        ]);

        $this->assertStringEndsWith('記帳金額：GBP 1,250.5', $this->pushedMessage());
    }

    /**
     * @return array<string, mixed>
     */
    private function detailListTotal(): array
    {
        return (array) $this->withToken($this->ownerJwt())
            ->getJson('/api/wallet/1/detail')
            ->assertOk()
            ->json('data.wallet.total');
    }

    private function ownerJwt(): string
    {
        return $this->userJwt(['id' => 1, 'name' => 'user-1', 'account' => 'owner', 'token' => 'user-token-1']);
    }

    private function addMixedDetails(): void
    {
        $this->addDetail(1, 1000, 'TWD');
        $this->addDetail(2, 200, 'GBP');
        $this->addDetail(3, 500, 'TWD', ['payment_wallet_user_id' => 20]);
        $this->addDetail(4, 3000, 'JPY', ['type' => 1, 'payment_wallet_user_id' => null]);
    }

    private function addPublicIncome(int $id, float|int $value, string $unit): void
    {
        $this->addDetail($id, $value, $unit, ['type' => 1, 'symbol_operation_type_id' => 1, 'payment_wallet_user_id' => null, 'users' => []]);
    }

    private function storePublicExpense(float|int $value, string $unit): TestResponse
    {
        Bus::fake([NotificationFCM::class]);

        return $this->withToken($this->ownerJwt())
            ->postJson('/api/wallet/1/detail', [
                'type' => 1, 'symbol_operation_type_id' => 2, 'title' => '公費', 'value' => $value, 'unit' => $unit, 'select_all' => true,
            ]);
    }
}
