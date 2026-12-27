<?php

declare(strict_types=1);

namespace App\Domain\Social\Enums;

/**
 * id_token 驗證結果分類，也是紀錄中的 result 值。
 */
enum SocialVerifyResultEnum: string
{
    /** 通過，且與 client 送的 social id 相同 */
    case VERIFIED = 'verified';
    /** 沒有送 id_token */
    case MISSING = 'missing';
    /** id_token 有效，但與 client 送的 social id 不同 */
    case MISMATCH = 'mismatch';
    /** id_token 已過期 */
    case EXPIRED = 'expired';
    /** id_token 屬於其他 channel／client */
    case CHANNEL_MISMATCH = 'channel_mismatch';
    /** provider 判定無效的其他原因（格式、簽章等） */
    case INVALID = 'invalid';
    /** 連不上 provider、逾時，或 provider 暫時無法服務 */
    case UNREACHABLE = 'unreachable';
    /** 後端沒有設定 channel id／client id */
    case NOT_CONFIGURED = 'not_configured';
    /** 不支援驗證的第三方類型 */
    case UNSUPPORTED = 'unsupported';
}
