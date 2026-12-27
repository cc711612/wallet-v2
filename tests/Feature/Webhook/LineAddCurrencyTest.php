<?php

declare(strict_types=1);

namespace Tests\Feature\Webhook;

use App\Domain\Gemini\Services\GeminiService;
use App\Domain\Social\Enums\SocialTypeEnum;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Webhook\Services\LineWebhookJobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 從 LINE 訊息到資料庫的完整流程：記帳幣別、金額與回覆文字。
 */
class LineAddCurrencyTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private string $prompt = '';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config(['bot.line.access_token' => 'fake-line-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.line.me/*' => Http::response([])]);

        $this->createUser(1, 'member');
        DB::table('socials')->insert([
            'id' => 1,
            'name' => 'line',
            'social_type' => SocialTypeEnum::SOCIAL_TYPE_LINE->value,
            'social_type_value' => 'U1',
        ]);
        DB::table('user_social')->insert(['user_id' => 1, 'social_id' => 1]);
        DB::table('categories')->insert(['id' => 9, 'wallet_id' => null, 'name' => '餐飲']);
    }

    /**
     * 台幣帳本的文字、金額與 AI 提示詞都必須和改用帳本幣別之前逐字相同。
     */
    #[DataProvider('twdLedgers')]
    public function test_twd_ledger_is_unchanged(?string $unit, ?int $decimalPlaces, string $message, string $aiAmount, int $expected): void
    {
        $this->ledger(1, $unit, $decimalPlaces);
        $this->send('/selected W0000001');

        [$confirm, $done] = $this->add($message, $aiAmount);

        $this->assertSame("帳本：wallet-1\n已分析記帳資料\n分類：餐飲\n金額：{$expected}\n名稱：午餐\n請確認是否正確？", $confirm);
        $this->assertSame("已新增記帳：午餐 {$expected}", $done);
        $this->assertStringContainsString('{"categoryId":<數字>,"amount":<整數>,"title":"<名稱>"}', $this->prompt);
        $this->assertDetail(1, 'TWD', (float) $expected);
    }

    public static function twdLedgers(): array
    {
        return [
            '台幣' => ['TWD', 0, 'add 午餐 1000', '1000', 1000],
            '台幣，帳本設兩位小數' => ['TWD', 2, 'add 午餐 99.5', '99.5', 100],
            '台幣，明寫外幣' => ['TWD', 0, 'add 午餐 1000 日圓', '1000', 1000],
            '沒有指定幣別（資料表預設）' => [null, null, 'add 午餐 1000', '1000', 1000],
            '幣別為空字串' => ['', null, 'add 午餐 1000', '1000', 1000],
        ];
    }

    #[DataProvider('foreignLedgers')]
    public function test_foreign_ledger_uses_its_own_currency(string $unit, int $decimalPlaces, string $aiAmount, string $text, float $value): void
    {
        $this->ledger(1, $unit, $decimalPlaces);
        $this->send('/selected W0000001');

        [$confirm, $done] = $this->add('add 午餐 '.$aiAmount, $aiAmount);

        $this->assertSame("帳本：wallet-1\n已分析記帳資料\n分類：餐飲\n金額：{$text}\n名稱：午餐\n請確認是否正確？", $confirm);
        $this->assertSame("已新增記帳：午餐 {$text}", $done);
        $format = $decimalPlaces === 0 ? '整數' : '數字，最多 '.min($decimalPlaces, 4).' 位小數';
        $this->assertStringContainsString('"amount":<'.$format.'>', $this->prompt);
        $this->assertDetail(1, $unit, $value);
    }

    public static function foreignLedgers(): array
    {
        return [
            '日圓' => ['JPY', 0, '1000', 'JPY 1000', 1000.0],
            '日圓，輸入小數時取整數' => ['JPY', 0, '1000.5', 'JPY 1001', 1001.0],
            '歐元，兩位小數' => ['EUR', 2, '3.5', 'EUR 3.5', 3.5],
            '歐元，超過兩位小數' => ['EUR', 2, '12.345', 'EUR 12.35', 12.35],
            '歐元，兩位小數但輸入整數' => ['EUR', 2, '20', 'EUR 20', 20.0],
            '歐元，帳本設零位小數' => ['EUR', 0, '3.5', 'EUR 4', 4.0],
            '小數位設定超過欄位上限' => ['EUR', 9, '0.12345', 'EUR 0.1235', 0.1235],
        ];
    }

    #[DataProvider('explicitTwdMessages')]
    public function test_explicit_twd_in_foreign_ledger_is_kept(string $message, string $unit): void
    {
        $this->ledger(1, 'JPY', 0);
        $this->send('/selected W0000001');

        [$confirm, $done] = $this->add($message, '300');

        $this->assertStringContainsString("金額：{$unit} 300\n", $confirm);
        $this->assertSame("已新增記帳：午餐 {$unit} 300", $done);
        $this->assertDetail(1, $unit, 300.0);
    }

    public static function explicitTwdMessages(): array
    {
        return [
            ['add 午餐 300 台幣', 'TWD'],
            ['add 午餐 300元新臺幣', 'TWD'],
            ['add 午餐 NT$300', 'TWD'],
            ['add 午餐 twd 300', 'TWD'],
            ['add 午餐 NT 300', 'TWD'],
            ['add 午餐 台幣：300', 'TWD'],
            ['add 午餐 台幣$300', 'TWD'],
            ['add 午餐 300 元（台幣）', 'TWD'],
            ['add 午餐 三百台幣', 'TWD'],
            ['add 午餐 ３００台币', 'TWD'],
            ['add 午餐 300塊錢台幣', 'TWD'],
            ['add 換台幣手續費 300', 'JPY'],
            ['add 午餐 1000円（台幣300）', 'JPY'],
            ['add restaurant 300', 'JPY'],
            ['add 台幣換匯手續費 300', 'JPY'],
            ['add 午餐 300 元', 'JPY'],
        ];
    }

    public function test_infinite_amount_is_rejected(): void
    {
        $this->ledger(1, 'EUR', 2);
        $this->send('/selected W0000001');
        $this->mockGemini('1e999');

        $this->assertSame('解析結果不完整，請重新輸入。', $this->send('add 午餐 1e999'));
        $this->assertFalse(Cache::has('line_add_pending_U1'));
    }

    public function test_switching_ledger_switches_currency(): void
    {
        $this->ledger(1, 'TWD', 0);
        $this->ledger(2, 'JPY', 0);

        $this->send('/selected W0000002');
        $this->assertSame('已新增記帳：午餐 JPY 1000', $this->add('add 午餐 1000', '1000')[1]);

        $this->send('/selected W0000001');
        $this->assertSame('已新增記帳：午餐 1000', $this->add('add 午餐 1000', '1000')[1]);

        $this->assertDetail(2, 'JPY', 1000.0);
        $this->assertDetail(1, 'TWD', 1000.0);
    }

    public function test_switching_ledger_before_confirming_keeps_confirmed_ledger_and_currency(): void
    {
        $this->ledger(1, 'TWD', 0);
        $this->ledger(2, 'JPY', 0);
        $this->send('/selected W0000002');
        $this->mockGemini('1000');
        $this->send('add 午餐 1000');
        $this->send('/selected W0000001');

        $this->assertSame('已新增記帳：午餐 JPY 1000', $this->send('完全正確'));

        $this->assertDetail(2, 'JPY', 1000.0);
        $this->assertSame(0, DB::table('wallet_details')->where('wallet_id', 1)->count());
    }

    /**
     * 部署當下已在等待確認的資料沒有 showUnit，要照使用者當時看到的內容寫入。
     */
    public function test_pending_data_created_before_deploy_is_confirmed_as_shown(): void
    {
        $this->ledger(1, 'JPY', 0);
        Cache::put('line_add_pending_U1', [
            'userId' => 1,
            'walletId' => 1,
            'payload' => ['title' => '午餐', 'amount' => 1000, 'categoryId' => 9, 'unit' => 'TWD', 'date' => '2026-12-27'],
        ], now()->addMinutes(5));

        $this->assertSame('已新增記帳：午餐 1000', $this->send('完全正確'));
        $this->assertDetail(1, 'TWD', 1000.0);
    }

    /**
     * LINE 只會建立全員分攤的一般支出；訊息寫「公費」「個人」也一樣，不影響公費餘額。
     */
    #[DataProvider('personalAndPublicMessages')]
    public function test_line_always_creates_shared_general_expense(string $message): void
    {
        $this->ledger(1, 'JPY', 0);
        DB::table('wallet_details')->insert([
            ['wallet_id' => 1, 'type' => WalletDetailType::PUBLIC_EXPENSE->value, 'symbol_operation_type_id' => SymbolOperationType::INCREMENT->value, 'title' => '公費', 'value' => 500, 'unit' => 'JPY', 'is_personal' => 0, 'select_all' => 1, 'date' => '2026-12-01', 'splits' => '[]'],
            ['wallet_id' => 1, 'type' => WalletDetailType::GENERAL_EXPENSE->value, 'symbol_operation_type_id' => SymbolOperationType::DECREMENT->value, 'title' => '個人', 'value' => 70, 'unit' => 'JPY', 'is_personal' => 1, 'select_all' => 0, 'date' => '2026-12-01', 'splits' => '[]'],
        ]);
        $this->send('/selected W0000001');

        $this->add($message, '1000');

        $this->assertDetail(1, 'JPY', 1000.0);
        $this->assertSame(1, DB::table('wallet_details')->where('is_personal', 1)->count());
        $this->assertSame(1, DB::table('wallet_details')->where('type', WalletDetailType::PUBLIC_EXPENSE->value)->count());
    }

    public static function personalAndPublicMessages(): array
    {
        return [['add 公費 午餐 1000'], ['add 個人 午餐 1000']];
    }

    private function ledger(int $id, ?string $unit, ?int $decimalPlaces): void
    {
        $this->createWallet($id, 1);
        $this->createWalletUser($id * 10, $id, 1, true);
        if ($unit !== null) {
            DB::table('wallets')->where('id', $id)->update(['unit' => $unit]);
        }
        if ($decimalPlaces !== null) {
            DB::table('wallets')->where('id', $id)->update(['properties' => json_encode(['decimalPlaces' => $decimalPlaces])]);
        }
    }

    /**
     * 送出記帳並按下「完全正確」。
     *
     * @return array{0:string, 1:string} 確認訊息、完成訊息
     */
    private function add(string $message, string $aiAmount): array
    {
        $this->mockGemini($aiAmount);

        return [$this->send($message), $this->send('完全正確')];
    }

    private function mockGemini(string $amount): void
    {
        $gemini = Mockery::mock(GeminiService::class);
        $gemini->shouldReceive('chat')->once()->andReturnUsing(function (array $messages) use ($amount): array {
            $this->prompt = (string) data_get($messages, '0.content');

            return ['candidates' => [['content' => ['parts' => [['text' => '{"categoryId":9,"amount":'.$amount.',"title":"午餐"}']]]]]];
        });
        $this->app->instance(GeminiService::class, $gemini);
    }

    /**
     * 模擬 LINE 事件，回傳送往 LINE（假）的回覆文字。
     */
    private function send(string $message): string
    {
        app(LineWebhookJobService::class)->relayWebhook(['events' => [[
            'replyToken' => 'reply-token',
            'source' => ['userId' => 'U1'],
            'message' => ['type' => 'text', 'text' => $message],
        ]]]);

        /** @var Request $request */
        $request = Http::recorded()->last()[0];
        $reply = $request->data()['messages'][0];

        return (string) ($reply['text'] ?? data_get($reply, 'template.text'));
    }

    private function assertDetail(int $walletId, string $unit, float $value): void
    {
        $details = DB::table('wallet_details')->where('wallet_id', $walletId)->where('title', '午餐')->get();
        $this->assertCount(1, $details);
        $detail = $details[0];

        $this->assertSame($unit, $detail->unit);
        $this->assertEqualsWithDelta($value, (float) $detail->value, 0.00001);
        $this->assertNull($detail->rates);
        $this->assertSame(WalletDetailType::GENERAL_EXPENSE->value, (int) $detail->type);
        $this->assertSame(SymbolOperationType::DECREMENT->value, (int) $detail->symbol_operation_type_id);
        $this->assertSame(0, (int) $detail->is_personal);
        $this->assertSame(1, (int) $detail->select_all);
        $this->assertSame($walletId * 10, (int) $detail->payment_wallet_user_id);
    }
}
