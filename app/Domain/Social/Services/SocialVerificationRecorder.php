<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\SocialTypeEnum;
use App\Domain\Social\Enums\SocialVerifyModeEnum;
use App\Domain\Social\Enums\SocialVerifyResultEnum;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 記錄 id_token 驗證分類，供 social:verification-stats 統計。
 * 只寫入固定的分類值與耗時，不接受也不寫入 token、social id 或使用者資料。
 */
class SocialVerificationRecorder
{
    public const CHANNEL = 'social_verification';

    public const MESSAGE = 'social_login.verification';

    public function record(SocialVerifyModeEnum $mode, int $socialType, SocialVerifyResultEnum $result, int $durationMs): void
    {
        try {
            Log::channel(self::CHANNEL)->info(self::MESSAGE, [
                'mode' => $mode->value,
                'provider' => self::provider($socialType),
                'result' => $result->value,
                'duration_ms' => $durationMs,
            ]);
        } catch (Throwable $exception) {
            // 紀錄寫不進去不可影響登入
            error_log('SocialVerificationRecorder: '.$exception::class);
        }
    }

    private static function provider(int $socialType): string
    {
        return match ($socialType) {
            SocialTypeEnum::SOCIAL_TYPE_LINE->value, SocialTypeEnum::SOCIAL_TYPE_LINE_AT->value => 'line',
            SocialTypeEnum::SOCIAL_TYPE_GOOGLE->value => 'google',
            default => 'other',
        };
    }
}
