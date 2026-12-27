<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Webhook\Services;

use App\Domain\Webhook\Services\TwdAmountDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TwdAmountDetectorTest extends TestCase
{
    #[DataProvider('explicitTwd')]
    public function test_explicit_twd_amount(string $message): void
    {
        $this->assertTrue(TwdAmountDetector::matches($message, 'JPY'));
    }

    public static function explicitTwd(): array
    {
        return self::cases([
            '午餐 300 台幣', '午餐 300台币', '午餐 NT$300', '午餐 NT300', '午餐 nt $300', '午餐 TWD 300', '午餐 300NTD',
            '午餐 300元台幣', '午餐 三百塊台幣', '午餐 ３００ 台幣', '午餐 300 元（台幣）', '午餐 300圓新臺幣',
            '午餐 300塊錢台幣', '午餐 台幣 約 300', '午餐 台幣大約300', '午餐 NT.300', '午餐 300ＴＷＤ', '午餐 ＮＴ＄３００',
            '午餐 叁佰台幣', '午餐 300k台幣', '午餐 台幣-300', '午餐 台幣，300', '午餐 台幣：300', '午餐 1,000台幣',
            '300台幣午餐', '300 台幣的午餐', '7-11 台幣 300', '2 杯咖啡 300台幣', '300台幣午餐 2 份',
            '換匯手續費 300 台幣', '換台幣手續費 300 台幣', '手續費台幣300', '300台幣手續費', '換燈泡 300台幣',
        ]);
    }

    #[DataProvider('uncertainOrLedgerCurrency')]
    public function test_uncertain_message_keeps_ledger_currency(string $message): void
    {
        $this->assertFalse(TwdAmountDetector::matches($message, 'JPY'));
    }

    public static function uncertainOrLedgerCurrency(): array
    {
        return self::cases([
            '午餐 300', '午餐 300 元', '午餐 $300', '午餐 1000円', '午餐 10 美元', 'restaurant 300', 'ntuc 300',
            '換台幣手續費 300', '台幣換匯手續費 300', '300 換台幣手續費', '台幣手續費 300', '300 台幣手續費',
            '1000 元 台幣換匯手續費', '換台幣 300', '換成新台幣 300', '換 1000 台幣手續費 300', '台幣匯率書 300',
            '不是台幣 300', '第 2 台幣商 500', '買 2 台幣錢包 500',
            '1000円（台幣210）', '1000円 台幣210', '台幣 1000 日圓', '1000 JPY 台幣 210', '1000 元（台幣 210）',
        ]);
    }

    public function test_ledger_currency_code_is_recognised_even_when_uncommon(): void
    {
        $this->assertFalse(TwdAmountDetector::matches('午餐 3 KWD（台幣 300）', 'KWD'));
    }

    /**
     * @param  array<int, string>  $messages
     * @return array<string, array{string}>
     */
    private static function cases(array $messages): array
    {
        return array_combine($messages, array_map(static fn (string $message): array => [$message], $messages));
    }
}
