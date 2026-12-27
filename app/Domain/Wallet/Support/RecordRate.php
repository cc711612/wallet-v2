<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Support;

/**
 * 明細的記帳匯率（純函式），規則與前端 src/app/utilities/record-rate.ts 相同，兩邊必須一起改。
 * 匯率定義：1 單位帳本幣別 = rate 單位外幣。
 */
final class RecordRate
{
    /**
     * 換算用匯率：明細存下的（大於 0）→ 帳本幣別本身為 1 → 全員指定金額時反推 → 當天匯率；都沒有時為 null。
     *
     * @param  array<int, array<string, mixed>>  $splits  指定金額（已是帳本幣別）
     * @param  callable(): int  $memberCount  分攤人數
     * @param  callable(): ?float  $currentRate  當天匯率
     */
    public static function resolve(
        float $value,
        ?float $storedRate,
        array $splits,
        callable $memberCount,
        callable $currentRate,
    ): ?float {
        if (self::isUsable($storedRate)) {
            return $storedRate;
        }

        $current = $currentRate();
        if ($current === 1.0) {
            return 1.0;
        }

        $implied = self::impliedRate($value, $splits, $memberCount);
        if (self::isUsable($implied)) {
            return $implied;
        }

        return $current !== null && $current > 0 ? $current : null;
    }

    /**
     * 換算成帳本幣別並無條件進位到帳本小數位（同前端 ceilToDecimal，每筆各自進位後才加總）。
     */
    public static function convert(float $value, float $rate, int $decimalPlaces): float
    {
        $number = $value / $rate;
        $rounded = (float) sprintf('%.'.$decimalPlaces.'F', $number);
        if ($number <= $rounded) {
            return $rounded;
        }

        $multiplier = 10.0 ** $decimalPlaces;

        return ceil($number * $multiplier) / $multiplier;
    }

    private static function isUsable(?float $rate): bool
    {
        return $rate !== null && $rate > 0;
    }

    /**
     * 全員都指定金額時，由 原幣金額／指定總和 反推存檔當時的匯率。
     *
     * @param  array<int, array<string, mixed>>  $splits
     * @param  callable(): int  $memberCount
     */
    private static function impliedRate(float $value, array $splits, callable $memberCount): ?float
    {
        if ($splits === [] || count($splits) !== $memberCount()) {
            return null;
        }

        $total = 0.0;
        foreach ($splits as $split) {
            $total += (float) ($split['value'] ?? 0);
        }

        return $total > 0 ? $value / $total : null;
    }
}
