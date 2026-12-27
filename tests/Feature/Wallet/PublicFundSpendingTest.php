<?php

declare(strict_types=1);

namespace Tests\Feature\Wallet;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsLedgerDetails;
use Tests\TestCase;

/**
 * 公費付的消費（一般消費、付款人是公費）要算進 LINE 結算與每月推播的公費總支出與總支出，不算任何成員代墊。
 */
class PublicFundSpendingTest extends TestCase
{
    use BuildsLedgerDetails;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-01-01 00:00:00', 'Asia/Taipei'));
        $this->createLedger('TWD', 0, [10, 20], '2026.12');
    }

    public function test_ledger_with_only_fund_paid_spending(): void
    {
        $this->addFundPaid(1, 3000);
        $this->addFundPaid(2, 1000);

        $this->assertTotals(fund: '4000', members: ['0', '0'], total: '4000');
    }

    public function test_mixed_ledger_full_messages(): void
    {
        Http::fake();
        $this->addMixedDetails();

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 3300',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 1000',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 500',
            '總支出金額: 4800',
            '--- 帳本明細分析 ---',
            '支出筆數: 4',
            '平均每筆支出: 1200',
            '近 30 天支出: 4800',
            '最高支出分類: 未分類 / 4800',
            '最高代墊成員: member-10 / 1000',
            '最大單筆: detail-5 / 3000 / 2026-12-20',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->lineSettlementMessage());

        $this->assertSame(implode("\r\n", [
            '帳本名稱: 2026.12',
            '公費總支出金額: 3300',
            '帳本成員: member-10',
            '帳本成員總代墊金額: 1000',
            '帳本成員: member-20',
            '帳本成員總代墊金額: 500',
            '總支出金額: 4800',
            '結算時間: 2027-01-01 00:00:00',
        ]), $this->monthlySettlementMessage());
        Http::assertNothingSent();
    }

    public function test_foreign_fund_paid_spending_is_converted(): void
    {
        $this->fakeCurrentRates(['TWD' => 1, 'JPY' => 4.76, 'GBP' => 0.0237]);
        $this->addDetail(1, 1000, 'TWD');
        $this->addFundPaid(2, 200, 'GBP');
        $this->addFundPaid(3, 480, 'JPY', ['rates' => 4.8]);

        $this->assertTotals(fund: '8539', members: ['1000', '0'], total: '9539');
    }

    public function test_foreign_fund_paid_spending_without_rate_is_listed_separately(): void
    {
        $this->fakeCurrentRates(null);
        $this->addDetail(1, 1000, 'TWD');
        $this->addFundPaid(2, 200, 'GBP');

        $this->assertTotals(fund: '0 + GBP 200', members: ['1000', '0'], total: '1000 + GBP 200');
        $this->assertStringContainsString('查不到匯率、以原幣分開列出: GBP', $this->monthlySettlementMessage());
    }

    public function test_personal_details_keep_each_message_scope(): void
    {
        $this->addDetail(1, 1000, 'TWD');
        $this->addFundPaid(2, 3000);
        $this->addDetail(3, 88, 'TWD', ['is_personal' => 1, 'users' => [10]]);

        // LINE 結算原本就含個人明細，每月推播原本就不含
        $this->assertMessageTotals($this->lineSettlementMessage(), '3000', ['1088', '0'], '4088');
        $this->assertMessageTotals($this->monthlySettlementMessage(), '3000', ['1000', '0'], '4000');
    }

    public function test_ledger_without_public_fund(): void
    {
        $this->addDetail(1, 1000, 'TWD');
        $this->addDetail(2, 500, 'TWD', ['payment_wallet_user_id' => 20]);

        $this->assertTotals(fund: '0', members: ['1000', '500'], total: '1500');
    }

    public function test_fund_income_is_not_spending(): void
    {
        $this->addDetail(1, 10000, 'TWD', ['type' => 1, 'symbol_operation_type_id' => 1, 'payment_wallet_user_id' => null]);
        // 前端不會產生，但 API 允許：付款人是公費的一般收入
        $this->addFundPaid(2, 700, 'TWD', ['symbol_operation_type_id' => 1]);

        $this->assertTotals(fund: '0', members: ['0', '0'], total: '0');
    }

    public function test_checked_out_details_and_closed_ledger_are_still_counted(): void
    {
        $this->addMixedDetails();
        DB::table('wallet_details')->update(['checkout_at' => '2026-12-25 12:00:00']);
        DB::table('wallets')->where('id', 1)->update(['status' => 0]);

        $this->assertTotals(fund: '3300', members: ['1000', '500'], total: '4800');
    }

    /**
     * 公費收入 10000、減少公費 300、公費付 3000、member-10 付 1000、member-20 付 500。
     */
    private function addMixedDetails(): void
    {
        $this->addDetail(1, 10000, 'TWD', ['type' => 1, 'symbol_operation_type_id' => 1, 'payment_wallet_user_id' => null]);
        $this->addDetail(2, 300, 'TWD', ['type' => 1, 'payment_wallet_user_id' => null]);
        $this->addDetail(3, 1000, 'TWD');
        $this->addDetail(4, 500, 'TWD', ['payment_wallet_user_id' => 20]);
        $this->addFundPaid(5, 3000);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function addFundPaid(int $id, float|int $value, string $unit = 'TWD', array $overrides = []): void
    {
        $this->addDetail($id, $value, $unit, ['payment_wallet_user_id' => null, 'select_all' => 1, ...$overrides]);
    }

    /**
     * @param  array<int, string>  $members
     */
    private function assertTotals(string $fund, array $members, string $total): void
    {
        $this->assertMessageTotals($this->lineSettlementMessage(), $fund, $members, $total);
        $this->assertMessageTotals($this->monthlySettlementMessage(), $fund, $members, $total);
    }

    /**
     * @param  array<int, string>  $members  依序為 member-10、member-20 的代墊
     */
    private function assertMessageTotals(string $message, string $fund, array $members, string $total): void
    {
        $this->assertStringContainsString(implode("\r\n", [
            '公費總支出金額: '.$fund,
            '帳本成員: member-10',
            '帳本成員總代墊金額: '.$members[0],
            '帳本成員: member-20',
            '帳本成員總代墊金額: '.$members[1],
            '總支出金額: '.$total,
        ])."\r\n", $message);
    }
}
