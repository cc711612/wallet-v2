<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Services\WalletService;
use App\Jobs\NotificationFCM;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsLedgerDetails;
use Tests\TestCase;

/**
 * 只有帳本幣別的帳本：訊息全文與數字要和加入多幣別換算之前逐字相同，也不可去查匯率。
 * 這個檔案的預期值是用換算前的程式跑出來的。
 */
class SingleCurrencyMessagesTest extends TestCase
{
    use BuildsLedgerDetails;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Taipei'));
        Http::fake();
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function ledgers(): array
    {
        return ['台幣' => ['TWD', 0], '日圓' => ['JPY', 0], '歐元兩位小數' => ['EUR', 2]];
    }

    #[DataProvider('ledgers')]
    public function test_messages_and_totals_are_unchanged(string $unit, int $decimalPlaces): void
    {
        $this->createLedger($unit, $decimalPlaces, [10, 20], '2026.12');
        // 小數位多於帳本設定時也維持原值，不進位
        $this->addDetail(1, 1000.1, $unit);
        $this->addDetail(2, 250.25, $unit, ['payment_wallet_user_id' => 20]);
        $this->addDetail(3, 0.2, $unit, ['rates' => 1]);
        $this->addDetail(4, 5000, $unit, ['type' => 1, 'symbol_operation_type_id' => 1, 'payment_wallet_user_id' => null]);
        $this->addDetail(5, 300, $unit, ['type' => 1, 'payment_wallet_user_id' => null]);
        $this->addDetail(6, 88, $unit, ['is_personal' => 1, 'users' => [10], 'date' => '2026-11-01']);

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 300',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 1088.3',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 250.25',
            '總支出金額: 1638.55',
            '--- 帳本明細分析 ---',
            '支出筆數: 5',
            '平均每筆支出: 327.71',
            '近 30 天支出: 1550.55',
            '最高支出分類: 未分類 / 1638.55',
            '最高代墊成員: member-10 / 1088.3',
            '最大單筆: detail-1 / 1000.1 / 2026-12-20',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->lineSettlementMessage());

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 300',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 1000.3',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 250.25',
            '總支出金額: 1550.55',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->monthlySettlementMessage());

        $this->assertEquals(
            ['public' => ['income' => 5000.0, 'expenses' => 300.0], 'income' => 5000.0, 'expenses' => 1638.55],
            app(WalletService::class)->calculation(1)['wallet']['total']
        );
        Http::assertNothingSent();
    }

    #[DataProvider('ledgers')]
    public function test_detail_list_total_is_unchanged(string $unit, int $decimalPlaces): void
    {
        $this->createLedger($unit, $decimalPlaces, [10, 20]);
        foreach ([1 => [1, 0.1], 2 => [1, 0.2], 3 => [1, 5000.125], 4 => [2, 300.5], 5 => [2, 7]] as $id => [$operation, $value]) {
            $this->addDetail($id, $value, $unit, ['type' => 1, 'symbol_operation_type_id' => $operation, 'payment_wallet_user_id' => null]);
        }

        $content = (string) $this->withToken($this->userJwt(['id' => 1, 'name' => 'user-1', 'account' => 'owner', 'token' => 'user-token-1']))
            ->getJson('/api/wallet/1/detail')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('"total":{"income":5000.425,"expenses":307.5}', $content);
        Http::assertNothingSent();
    }

    public function test_new_detail_push_is_unchanged(): void
    {
        $this->createLedger('JPY', 0, [10, 20]);
        Bus::fake([NotificationFCM::class]);
        WalletDetailEntity::query()->create([
            'wallet_id' => 1, 'type' => 2, 'symbol_operation_type_id' => 2, 'title' => '拉麵', 'value' => 1234.5,
            'select_all' => false, 'is_personal' => false, 'unit' => 'JPY', 'date' => '2026-12-27', 'splits' => [],
        ]);

        $this->assertSame(
            "有一筆新的記帳資料\r\n帳本名稱：旅行\r\n記帳日期：2026-12-27\r\n記帳名稱：拉麵\r\n記帳金額：1,235",
            $this->pushedMessage()
        );
    }
}
