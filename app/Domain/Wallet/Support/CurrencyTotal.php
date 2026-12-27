<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Support;

/**
 * 換算成帳本幣別的合計；查不到匯率的幣別以原幣分開記錄，不可併入合計。
 */
final readonly class CurrencyTotal
{
    /**
     * @param  array<string, float>  $unconverted  幣別 => 原幣合計
     */
    public function __construct(
        public float $amount = 0.0,
        public array $unconverted = [],
    ) {}

    /**
     * 訊息用文字：全部換算成功時與直接印出金額相同，否則列為「5000 + GBP 200」。
     *
     * @param  array<string, float>  $unconverted
     */
    public static function text(float $amount, array $unconverted = []): string
    {
        $text = (string) $amount;
        foreach ($unconverted as $unit => $value) {
            $text .= ' + '.$unit.' '.$value;
        }

        return $text;
    }

    /**
     * API 用的收支總計；只有查不到匯率時才多一個 unconverted，平常的回傳結構不變。
     *
     * @return array{income: float, expenses: float, unconverted?: array<string, array{income: float, expenses: float}>}
     */
    public static function incomeAndExpenses(self $income, self $expenses): array
    {
        $unconverted = [];
        foreach (array_keys($income->unconverted + $expenses->unconverted) as $unit) {
            $unconverted[$unit] = [
                'income' => $income->unconverted[$unit] ?? 0.0,
                'expenses' => $expenses->unconverted[$unit] ?? 0.0,
            ];
        }

        return ['income' => $income->amount, 'expenses' => $expenses->amount]
            + ($unconverted === [] ? [] : ['unconverted' => $unconverted]);
    }

    public function __toString(): string
    {
        return self::text($this->amount, $this->unconverted);
    }
}
