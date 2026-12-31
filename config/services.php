<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'exchangeRate' => [
        'domain' => env('EXCHANGERATE_URI', ''),
        'history' => env('EXCHANGERATE_HISTORY_URI', ''),
        'apiKey' => env('EXCHANGERATE_API_KEY', ''),
    ],

    'notification' => [
        'url' => env('NOTIFICATION_SERVICE_URL', ''),
        'key' => env('NOTIFICATION_SERVICE_KEY', ''),
        'retry_times' => env('NOTIFICATION_RETRY_TIMES', 3),
        'retry_delay_ms' => env('NOTIFICATION_RETRY_DELAY_MS', 500),
        // 推播走哪個服務：v1 = 舊 notification（/api/v1/firebase/batch），v2 = notify（/api/v2/messages）
        'driver' => env('NOTIFICATION_DRIVER', 'v1'),
    ],

    // notify v2（Go 推播服務）。金鑰已預先註冊在 notify 端，呼叫時不再傳 Firebase 私鑰
    'notify_v2' => [
        'url' => env('NOTIFY_V2_URL', 'https://notification.usongrat.tw'),
        // app token（nk_...），只放在環境變數，不設預設值
        'token' => env('NOTIFY_V2_TOKEN'),
        // 需大於 notify 的請求總期限（NOTIFY_REQUEST_DEADLINE，35s），且小於 queue worker --timeout（120s）
        'timeout' => (int) env('NOTIFY_V2_TIMEOUT', 40),
    ],

    'jwt' => [
        // HS256 簽章金鑰，必填且至少 32 字元（openssl rand -base64 48）。未設定時簽發與驗證都會拒絕
        'secret' => env('JWT_SECRET', ''),
        // 驗證 exp / nbf 時容許的時鐘誤差（秒）
        'leeway' => (int) env('JWT_LEEWAY', 60),
    ],

    // 第三方登入：checkBind 時向 provider 驗證 id_token
    'social_login' => [
        // off = 不驗證；observe = 驗證並記錄分類，登入結果不受影響；enforce = 未通過就拒絕
        // 沒設定時沿用下方 verify_token；值無法辨識時，verify_token 為 true 採 enforce，否則採 observe
        // 次數查詢：php artisan social:verification-stats
        'verify_mode' => env('SOCIAL_LOGIN_VERIFY_MODE'),
        // 舊開關：true = enforce（預設）、false = off
        'verify_token' => (bool) env('SOCIAL_LOGIN_VERIFY_TOKEN', true),
    ],

    'line_login' => [
        'channel_id' => env('LINE_LOGIN_CHANNEL_ID', ''),
    ],

    'google_login' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOOGLE_LOGIN_CLIENT_IDS', ''))))),
    ],

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'),
        'api_version' => env('GEMINI_API_VERSION', 'v1beta'),
        'default_model' => env('GEMINI_DEFAULT_MODEL', 'gemini-2.0-flash'),
        'timeout' => env('GEMINI_TIMEOUT', 15),
        'retry_times' => env('GEMINI_RETRY_TIMES', 3),
        'retry_delay_ms' => env('GEMINI_RETRY_DELAY_MS', 2000),
    ],

    // 銀行刷卡推播自動記帳（POST /api/wallet/{wallet}/detail/ingest）
    'ingest' => [
        // 規則解析失敗時是否改用 Gemini 備援（預設關閉；開啟後遮罩過的推播原文會送到 Gemini）
        'ai_enabled' => (bool) env('INGEST_AI_ENABLED', false),
        // 模板都不命中時是否改用啟發式關鍵字規則（預設關閉；held-out 驗收約 33% 非消費誤記，不建議正式環境開啟）
        'heuristic_enabled' => (bool) env('INGEST_HEURISTIC_ENABLED', false),
        // 同一則推播併發時，等待前一個請求完成的秒數
        'lock_wait_seconds' => (int) env('INGEST_LOCK_WAIT_SECONDS', 10),
    ],

    'easysplit' => [
        'app_url' => env('EASYSPLIT_APP_URL', 'https://easysplit.usongrat.tw'),
        'logo_path' => env('EASYSPLIT_LOGO_PATH', '/images/logo.png'),
        'frame_icon_path' => env('EASYSPLIT_FRAME_ICON_PATH', '/assets/images/Frame.svg'),
        'bot_id' => env('EASYSPLIT_BOT_ID', 'Easysplit-App'),
    ],

];
