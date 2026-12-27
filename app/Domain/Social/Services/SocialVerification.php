<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\SocialVerifyResultEnum;

/**
 * 一次 id_token 驗證的結果；只有 VERIFIED 時才有 subject。
 */
final readonly class SocialVerification
{
    private function __construct(
        public SocialVerifyResultEnum $result,
        public ?string $subject = null,
    ) {}

    public static function verified(string $subject): self
    {
        return new self(SocialVerifyResultEnum::VERIFIED, $subject);
    }

    public static function failed(SocialVerifyResultEnum $result): self
    {
        return new self($result);
    }
}
