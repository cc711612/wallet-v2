<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Social;

use App\Domain\Social\Enums\SocialVerifyModeEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SocialVerifyModeEnumTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool, SocialVerifyModeEnum, bool}>
     */
    public static function modes(): array
    {
        return [
            'off 優先於舊布林值' => ['off', true, SocialVerifyModeEnum::OFF, false],
            'observe 優先於舊布林值' => ['observe', true, SocialVerifyModeEnum::OBSERVE, false],
            'enforce 優先於舊布林值' => ['enforce', false, SocialVerifyModeEnum::ENFORCE, false],
            '忽略大小寫與空白' => [' Observe ', false, SocialVerifyModeEnum::OBSERVE, false],
            '沒設定，舊值關閉' => [null, false, SocialVerifyModeEnum::OFF, false],
            '沒設定，舊值開啟' => [null, true, SocialVerifyModeEnum::ENFORCE, false],
            '空字串，舊值關閉' => ['', false, SocialVerifyModeEnum::OFF, false],
            '空白，舊值開啟' => ['  ', true, SocialVerifyModeEnum::ENFORCE, false],
            '無法辨識，舊值關閉' => ['obsreve', false, SocialVerifyModeEnum::OBSERVE, true],
            '無法辨識，舊值開啟' => ['obsreve', true, SocialVerifyModeEnum::ENFORCE, true],
            'env 轉成布林 true' => [true, false, SocialVerifyModeEnum::OBSERVE, true],
            'env 轉成布林 false' => [false, true, SocialVerifyModeEnum::ENFORCE, true],
        ];
    }

    #[DataProvider('modes')]
    public function test_resolves_mode(mixed $mode, bool $legacy, SocialVerifyModeEnum $expected, bool $invalid): void
    {
        $this->assertSame($expected, SocialVerifyModeEnum::resolve($mode, $legacy));
        $this->assertSame($invalid, SocialVerifyModeEnum::isInvalid($mode));
    }
}
