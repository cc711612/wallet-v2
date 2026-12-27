<?php

declare(strict_types=1);

namespace App\Domain\Social\Services;

use App\Domain\Social\Enums\SocialVerifyModeEnum;
use App\Domain\Social\Enums\SocialVerifyResultEnum;
use App\Domain\Social\Repositories\SocialServiceRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class SocialService
{
    /** 只記錄時向 provider 驗證的總時限（秒），也是登入最多多等的時間 */
    private const OBSERVE_TIMEOUT = 2.0;

    /** 強制驗證時的總時限（秒） */
    private const ENFORCE_TIMEOUT = 5.0;

    /**
     * @return void
     */
    public function __construct(
        private SocialServiceRepositoryInterface $socialRepository,
        private SocialTokenVerifier $socialTokenVerifier,
        private SocialVerificationRecorder $socialVerificationRecorder,
    ) {}

    /**
     * 檢查社群帳號是否已綁定。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function checkBind(array $payload): array
    {
        $socialType = (int) ($payload['socialType'] ?? 0);
        $socialTypeValue = (string) ($payload['socialTypeValue'] ?? '');

        $mode = SocialVerifyModeEnum::resolve(
            config('services.social_login.verify_mode'),
            (bool) config('services.social_login.verify_token', true),
        );
        if ($mode !== SocialVerifyModeEnum::OFF) {
            $verification = $this->verifyIdToken($mode, $socialType, $socialTypeValue, (string) ($payload['id_token'] ?? ''));

            // 強制時以 provider 回傳的 sub 為準；只記錄時結果不影響登入
            if ($mode === SocialVerifyModeEnum::ENFORCE) {
                if ($verification->subject === null) {
                    // 前端依此訊息判斷是否要重新登入，修改時需一併調整
                    throw new RuntimeException('第三方登入驗證失敗');
                }

                $socialTypeValue = $verification->subject;
            }
        }

        $social = $this->socialRepository->findByTypeAndValue($socialType, $socialTypeValue);
        $bindToken = Str::random(12);

        if ($social !== null && (int) ($social['user_id'] ?? 0) > 0) {
            Cache::put(
                sprintf('auth.thirdParty.%s.%s', $socialType, $bindToken),
                ['user_id' => (int) $social['user_id']],
                now()->addMinutes(5)
            );

            return ['action' => 'bind', 'token' => $bindToken];
        }

        $upserted = $this->socialRepository->updateOrCreateByTypeAndValue($socialType, $socialTypeValue, $payload);
        Cache::put('registerByToken_'.$bindToken, $upserted, now()->addMinutes(5));

        return [
            'action' => 'not bind',
            'token' => $bindToken,
        ];
    }

    private function verifyIdToken(SocialVerifyModeEnum $mode, int $socialType, string $socialTypeValue, string $idToken): SocialVerification
    {
        $startedAt = hrtime(true);
        $verification = $this->socialTokenVerifier->verify(
            $socialType,
            $idToken,
            $socialTypeValue,
            $mode === SocialVerifyModeEnum::ENFORCE ? self::ENFORCE_TIMEOUT : self::OBSERVE_TIMEOUT,
        );
        $this->socialVerificationRecorder->record($mode, $socialType, $verification->result, intdiv(hrtime(true) - $startedAt, 1_000_000));

        if ($mode === SocialVerifyModeEnum::ENFORCE && $verification->result === SocialVerifyResultEnum::NOT_CONFIGURED) {
            rescue(static fn () => Log::error('SocialService: 第三方登入驗證已強制，但 provider 的 channel id／client id 未設定', ['social_type' => $socialType]), report: false);
        }

        return $verification;
    }

    /**
     * 綁定社群帳號到目前使用者。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function bind(array $payload): array
    {
        $token = (string) ($payload['token'] ?? '');
        $userId = (int) data_get($payload, 'user.id', 0);
        $social = Cache::pull('registerByToken_'.$token);
        if (! is_array($social) || (int) ($social['id'] ?? 0) <= 0 || $userId <= 0) {
            throw new RuntimeException('token is invalid');
        }

        $this->socialRepository->bindSocialToUser((int) $social['id'], $userId);

        return ['bound' => true];
    }

    /**
     * 解除社群綁定。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function unBind(array $payload): array
    {
        $userId = (int) data_get($payload, 'user.id', 0);
        $socialType = (int) ($payload['socialType'] ?? 0);
        if ($userId <= 0 || $socialType <= 0) {
            return ['unbound' => false];
        }

        $this->socialRepository->unbindSocialByTypeAndUser($socialType, $userId);

        return ['unbound' => true];
    }

    /**
     * 取得使用者第三方綁定列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->socialRepository->listSocialsByUserId($userId);
    }
}
