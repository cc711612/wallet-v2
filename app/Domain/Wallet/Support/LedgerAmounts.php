<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Support;

use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletUserEntity;
use App\Domain\Wallet\Enums\WalletDetailType;
use Closure;

/**
 * 一組明細換算成帳本幣別的金額；由 WalletCurrencyConverter 建立。
 */
final class LedgerAmounts
{
    /** @var array<string, float>|null 第一次需要當天匯率時才載入 */
    private ?array $currentRates = null;

    /** @var array<int, int> 帳本 id => 成員數 */
    private array $walletMemberCounts = [];

    /**
     * @param  bool  $hasForeign  這組明細是否含有帳本幣別以外的幣別
     * @param  Closure(): array<string, float>  $loadRates
     */
    public function __construct(
        public readonly string $unit,
        public readonly int $decimalPlaces,
        public readonly bool $hasForeign,
        private readonly Closure $loadRates,
    ) {}

    /**
     * 單筆金額（帳本幣別）；查不到匯率時為 null，不可當成 1:1。
     * 整組都是帳本幣別時不換算也不進位，維持原值。
     */
    public function amountOf(WalletDetailEntity $detail): ?float
    {
        $value = (float) $detail->value;
        if (! $this->hasForeign) {
            return $value;
        }

        $rate = RecordRate::resolve(
            $value,
            $detail->rates === null ? null : (float) $detail->rates,
            is_array($detail->splits) ? $detail->splits : [],
            fn (): int => $this->memberCount($detail),
            fn (): ?float => $this->currentRate((string) $detail->unit),
        );

        return $rate === null ? null : RecordRate::convert($value, $rate, $this->decimalPlaces);
    }

    /**
     * 查不到匯率的個人明細：不列出幣別與金額，也不計入合計，呼叫端只說明有明細未計入。
     */
    public function isWithheld(WalletDetailEntity $detail): bool
    {
        return $detail->is_personal && $this->amountOf($detail) === null;
    }

    /**
     * 加總；查不到匯率的明細依原幣分開加總。
     *
     * @param  iterable<WalletDetailEntity>  $details
     */
    public function sum(iterable $details): CurrencyTotal
    {
        return $this->net($details, []);
    }

    /**
     * 收入減支出。
     *
     * @param  iterable<WalletDetailEntity>  $incomes
     * @param  iterable<WalletDetailEntity>  $expenses
     */
    public function net(iterable $incomes, iterable $expenses): CurrencyTotal
    {
        $amount = 0.0;
        $unconverted = [];

        foreach ([[1, $incomes], [-1, $expenses]] as [$sign, $details]) {
            foreach ($details as $detail) {
                $converted = $this->amountOf($detail);
                if ($converted === null) {
                    $unit = (string) $detail->unit;
                    // 金額欄位最多 4 位小數，去掉浮點尾數
                    $unconverted[$unit] = round(($unconverted[$unit] ?? 0.0) + $sign * (float) $detail->value, 4);

                    continue;
                }

                $amount += $sign * $converted;
                if ($this->hasForeign) {
                    $amount = round($amount, $this->decimalPlaces);
                }
            }
        }

        return new CurrencyTotal($amount, $unconverted);
    }

    /**
     * 結算訊息的幣別說明；整組都是帳本幣別時沒有說明，訊息與原本相同。
     *
     * @param  array<int, string>  $unconvertedUnits
     * @return array<int, string>
     */
    public function notes(array $unconvertedUnits): array
    {
        if (! $this->hasForeign) {
            return [];
        }

        return $unconvertedUnits === []
            ? ['以上金額已換算為 '.$this->unit]
            : [
                '其餘金額已換算為 '.$this->unit,
                '查不到匯率、以原幣分開列出: '.implode('、', $unconvertedUnits),
            ];
    }

    private function currentRate(string $unit): ?float
    {
        if ($unit === $this->unit) {
            return 1.0;
        }

        $this->currentRates ??= ($this->loadRates)();

        return $this->currentRates[$unit] ?? null;
    }

    /**
     * 分攤人數；公費付款沒有指定成員，視為全帳本（同明細列表 API 回給前端的 users）。
     */
    private function memberCount(WalletDetailEntity $detail): int
    {
        if ((int) $detail->type === WalletDetailType::PUBLIC_EXPENSE->value && ! $detail->payment_wallet_user_id) {
            $walletId = (int) $detail->wallet_id;

            return $this->walletMemberCounts[$walletId] ??= WalletUserEntity::query()->where('wallet_id', $walletId)->count();
        }

        return $detail->users->count();
    }
}
