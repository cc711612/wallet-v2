<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

/**
 * 第三方登入向 provider 驗證 id_token 的模式。
 */
enum SocialVerifyModeEnum: string
{
    /** 不驗證、不記錄 */
    case OFF = 'off';
    /** 驗證並記錄分類，登入結果與 off 相同 */
    case OBSERVE = 'observe';
    /** 驗證未通過就拒絕登入 */
    case ENFORCE = 'enforce';

    /**
     * 依設定決定模式：
     * - 沒設定：沿用舊布林值（true = enforce、false = off）
     * - 無法辨識：舊布林值為 true 時採 enforce，否則採 observe（不中斷登入，但會留下紀錄）
     */
    public static function resolve(mixed $mode, bool $legacyEnabled): self
    {
        if (self::isUnset($mode)) {
            return $legacyEnabled ? self::ENFORCE : self::OFF;
        }

        return self::parse($mode) ?? ($legacyEnabled ? self::ENFORCE : self::OBSERVE);
    }

    public static function isInvalid(mixed $mode): bool
    {
        return ! self::isUnset($mode) && self::parse($mode) === null;
    }

    private static function isUnset(mixed $mode): bool
    {
        return $mode === null || (is_string($mode) && trim($mode) === '');
    }

    private static function parse(mixed $mode): ?self
    {
        return is_string($mode) ? self::tryFrom(strtolower(trim($mode))) : null;
    }
}
