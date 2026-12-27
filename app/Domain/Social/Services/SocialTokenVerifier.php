<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\SocialTypeEnum;
use App\Domain\Social\Enums\SocialVerifyResultEnum;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\Telescope;
use Throwable;

/**
 * 向第三方 provider 驗證 client 送來的 id_token，取得 provider 端的使用者 id（sub）。
 * 不會拋出例外；只有 result 為 VERIFIED 才代表驗證通過，其餘分類一律視為未通過。
 */
class SocialTokenVerifier
{
    /**
     * @param  string  $claimedValue  client 送的 social id，空字串代表不比對
     * @param  float  $timeout  向 provider 請求的總時限（秒，含連線）
     */
    public function verify(int $socialType, string $idToken, string $claimedValue, float $timeout): SocialVerification
    {
        try {
            $verification = match ($socialType) {
                SocialTypeEnum::SOCIAL_TYPE_LINE->value, SocialTypeEnum::SOCIAL_TYPE_LINE_AT->value => $this->verifyLine($idToken, $timeout),
                SocialTypeEnum::SOCIAL_TYPE_GOOGLE->value => $this->verifyGoogle($idToken, $timeout),
                default => SocialVerification::failed(SocialVerifyResultEnum::UNSUPPORTED),
            };
        } catch (Throwable $exception) {
            // 只記例外類別：訊息可能含請求網址與參數。紀錄寫不進去不可影響登入
            rescue(static fn () => Log::warning('SocialTokenVerifier: provider 驗證失敗', ['social_type' => $socialType, 'error' => $exception::class]), report: false);

            return SocialVerification::failed(SocialVerifyResultEnum::UNREACHABLE);
        }

        if ($verification->subject !== null && $claimedValue !== '' && ! hash_equals($verification->subject, $claimedValue)) {
            return SocialVerification::failed(SocialVerifyResultEnum::MISMATCH);
        }

        return $verification;
    }

    /**
     * LINE Login：POST /oauth2/v2.1/verify（id_token + client_id），LINE 會驗簽、aud、exp。
     */
    private function verifyLine(string $idToken, float $timeout): SocialVerification
    {
        $channelId = trim((string) config('services.line_login.channel_id', ''));
        if ($channelId === '') {
            return SocialVerification::failed(SocialVerifyResultEnum::NOT_CONFIGURED);
        }
        if ($idToken === '') {
            return SocialVerification::failed(SocialVerifyResultEnum::MISSING);
        }

        $response = $this->withoutTelescope(static fn (): Response => Http::asForm()
            ->connectTimeout($timeout)
            ->timeout($timeout)
            ->post('https://api.line.me/oauth2/v2.1/verify', [
                'id_token' => $idToken,
                'client_id' => $channelId,
            ]));

        if (! $response->successful()) {
            return SocialVerification::failed($this->isProviderUnavailable($response)
                ? SocialVerifyResultEnum::UNREACHABLE
                : $this->classifyLineError((string) data_get($response->json(), 'error_description', '')));
        }

        $sub = (string) data_get($response->json(), 'sub', '');
        $aud = (string) data_get($response->json(), 'aud', '');

        return match (true) {
            $sub === '' => SocialVerification::failed(SocialVerifyResultEnum::INVALID),
            $aud !== $channelId => SocialVerification::failed(SocialVerifyResultEnum::CHANNEL_MISMATCH),
            default => SocialVerification::verified($sub),
        };
    }

    /**
     * 依 LINE 文件的 error_description 分類。
     *
     * @see https://developers.line.biz/en/reference/line-login/#verify-id-token
     */
    private function classifyLineError(string $description): SocialVerifyResultEnum
    {
        $description = strtolower($description);

        return match (true) {
            str_contains($description, 'expired') => SocialVerifyResultEnum::EXPIRED,
            str_contains($description, 'audience') => SocialVerifyResultEnum::CHANNEL_MISMATCH,
            default => SocialVerifyResultEnum::INVALID,
        };
    }

    /**
     * Google：GET oauth2.googleapis.com/tokeninfo，並比對 aud 是否為本服務的 client id。
     */
    private function verifyGoogle(string $idToken, float $timeout): SocialVerification
    {
        /** @var array<int, string> $clientIds */
        $clientIds = (array) config('services.google_login.client_ids', []);
        if ($clientIds === []) {
            return SocialVerification::failed(SocialVerifyResultEnum::NOT_CONFIGURED);
        }
        if ($idToken === '') {
            return SocialVerification::failed(SocialVerifyResultEnum::MISSING);
        }

        $response = $this->withoutTelescope(static fn (): Response => Http::connectTimeout($timeout)
            ->timeout($timeout)
            ->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $idToken]));
        if (! $response->successful()) {
            return SocialVerification::failed($this->isProviderUnavailable($response)
                ? SocialVerifyResultEnum::UNREACHABLE
                : SocialVerifyResultEnum::INVALID);
        }

        $sub = (string) data_get($response->json(), 'sub', '');
        $aud = (string) data_get($response->json(), 'aud', '');
        $iss = (string) data_get($response->json(), 'iss', '');
        $exp = (int) data_get($response->json(), 'exp', 0);

        return match (true) {
            $sub === '' || ! in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true) => SocialVerification::failed(SocialVerifyResultEnum::INVALID),
            ! in_array($aud, $clientIds, true) => SocialVerification::failed(SocialVerifyResultEnum::CHANNEL_MISMATCH),
            $exp < now()->timestamp => SocialVerification::failed(SocialVerifyResultEnum::EXPIRED),
            default => SocialVerification::verified($sub),
        };
    }

    private function isProviderUnavailable(Response $response): bool
    {
        return $response->serverError() || $response->status() === 429;
    }

    /**
     * 驗證請求與回應含 id_token 和使用者資料，不讓 Telescope 存下來。
     *
     * @param  callable(): Response  $request
     */
    private function withoutTelescope(callable $request): Response
    {
        return Telescope::withoutRecording($request);
    }
}
