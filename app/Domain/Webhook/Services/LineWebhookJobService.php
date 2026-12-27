<?php

declare(strict_types=1);

namespace App\Domain\Webhook\Services;

use App\Domain\Gemini\Services\GeminiService;
use App\Domain\Wallet\Support\CurrencyTotal;
use App\Domain\Webhook\Repositories\LineWebhookJobRepositoryInterface;
use App\Jobs\CreateWalletDetailJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class LineWebhookJobService
{
    private const ADD_CONFIRM_CACHE_PREFIX = 'line_add_pending_';

    private const DEFAULT_UNIT = 'TWD';

    /** wallet_details.value 為 decimal(19,4) */
    private const MAX_DECIMAL_PLACES = 4;

    /**
     * @param  WalletService  $walletService
     * @return void
     */
    public function __construct(
        private LineWebhookJobRepositoryInterface $lineWebhookJobRepository,
        private GeminiService $geminiService,
    ) {}

    /**
     * 接收 LINE webhook 事件並分派指令處理。
     *
     * @param  array<string, mixed>  $payload
     */
    public function relayWebhook(array $payload): void
    {
        $events = (array) ($payload['events'] ?? []);
        foreach ($events as $event) {
            $lineUserId = (string) data_get($event, 'source.userId', '');
            $replyToken = (string) data_get($event, 'replyToken', '');
            $messageType = (string) data_get($event, 'message.type', '');
            $message = trim((string) data_get($event, 'message.text', ''));

            if ($lineUserId === '' || $replyToken === '' || $messageType !== 'text') {
                continue;
            }

            $userId = $this->lineWebhookJobRepository->findUserIdByLineUserId($lineUserId);
            if ($userId === null) {
                $this->lineWebhookJobRepository->replyText($replyToken, '無法找到對應的使用者，請確認您的帳號是否已綁定。');

                continue;
            }

            if ($this->isWalletCommand($message)) {
                $this->handleWalletCommand($userId, $replyToken);

                continue;
            }

            if ($this->isConfirmAddCommand($message)) {
                $this->handleConfirmAddCommand($lineUserId, $userId, $replyToken);

                continue;
            }

            if ($this->isRejectAddCommand($message)) {
                $this->handleRejectAddCommand($lineUserId, $replyToken);

                continue;
            }

            if ($this->isSelectedCommand($message)) {
                $this->handleSelectedCommand($lineUserId, $userId, $message, $replyToken);

                continue;
            }

            if ($this->isAddCommand($message)) {
                $this->handleAddCommand($lineUserId, $userId, $message, $replyToken);

                continue;
            }

            if ($this->isCalculateCommand($message)) {
                $this->handleCalculateCommand($lineUserId, $userId, $replyToken);

                continue;
            }

            $this->lineWebhookJobRepository->replyText($replyToken, "可用指令:\n/wallets\n/selected <帳本代碼>\nadd <項目> <金額>\n/calculate");
        }
    }

    /**
     * 判斷是否為帳本列表指令。
     */
    private function isWalletCommand(string $message): bool
    {
        $lower = Str::lower($message);

        return Str::startsWith($lower, '/wallets') || Str::contains($message, ['帳本', '列表']);
    }

    /**
     * 判斷是否為切換帳本指令。
     */
    private function isSelectedCommand(string $message): bool
    {
        return Str::startsWith(Str::lower($message), '/selected ');
    }

    /**
     * 判斷是否為新增記帳指令。
     */
    private function isAddCommand(string $message): bool
    {
        $lower = Str::lower($message);

        return Str::startsWith($lower, 'add ') || Str::contains($message, '新增');
    }

    /**
     * 判斷是否為結算指令。
     */
    private function isCalculateCommand(string $message): bool
    {
        $lower = Str::lower($message);

        return Str::startsWith($lower, '/calculate') || Str::contains($message, '結算');
    }

    /**
     * 判斷是否為確認新增回覆。
     */
    private function isConfirmAddCommand(string $message): bool
    {
        return Str::startsWith($message, '完全正確');
    }

    /**
     * 判斷是否為取消新增回覆。
     */
    private function isRejectAddCommand(string $message): bool
    {
        return Str::startsWith($message, '錯誤資訊');
    }

    /**
     * 回覆可用帳本列表。
     */
    private function handleWalletCommand(int $userId, string $replyToken): void
    {
        $wallets = $this->lineWebhookJobRepository->listWalletsByUserId($userId);
        if ($wallets === []) {
            $this->lineWebhookJobRepository->replyText($replyToken, '目前沒有可用帳本');

            return;
        }

        $this->lineWebhookJobRepository->replyWalletSelectionTemplate($replyToken, $wallets);
    }

    /**
     * 切換目前操作帳本。
     */
    private function handleSelectedCommand(string $lineUserId, int $userId, string $message, string $replyToken): void
    {
        $code = trim((string) Str::after($message, '/selected '));
        $wallet = $this->lineWebhookJobRepository->findWalletByCodeForUser($userId, $code);
        if ($wallet === null) {
            $this->lineWebhookJobRepository->replyText($replyToken, '查無此帳本 '.$code.'，請重新選擇');

            return;
        }

        $walletId = (int) ($wallet['id'] ?? 0);
        Cache::put($this->connectedWalletCacheKey($userId), $walletId, now()->addYear());
        $this->lineWebhookJobRepository->updateSocialWalletIdByLineUserId($lineUserId, $walletId);

        $this->lineWebhookJobRepository->replyText($replyToken, '已選擇帳本: '.(string) ($wallet['title'] ?? ''));
    }

    /**
     * 解析 add 指令並建立待確認資料。
     */
    private function handleAddCommand(string $lineUserId, int $userId, string $message, string $replyToken): void
    {
        $walletId = $this->connectedWalletId($lineUserId, $userId);
        if ($walletId === null) {
            $this->lineWebhookJobRepository->replyText($replyToken, '請先選擇帳本，輸入 /wallets 查看列表');

            return;
        }

        $raw = trim(str_replace(['add ', '新增'], '', $message));
        if ($raw === '') {
            $this->lineWebhookJobRepository->replyText($replyToken, '請輸入新增內容，例如: add 午餐 120');

            return;
        }

        $categories = $this->lineWebhookJobRepository->listCategories();
        if ($categories === []) {
            $this->lineWebhookJobRepository->replyText($replyToken, '目前尚未設定分類，請先建立分類。');

            return;
        }

        $currency = $this->resolveAddCurrency($walletId, $raw);

        try {
            $normalized = $this->normalizeAddCommandByAi($raw, $categories, $currency['decimalPlaces']);
        } catch (RuntimeException $exception) {
            Log::error('LineWebhookJobService handleAddCommand failed', [
                'message' => $exception->getMessage(),
                'raw' => $raw,
            ]);
            $this->lineWebhookJobRepository->replyText($replyToken, $exception->getMessage());

            return;
        }

        $categoryId = (int) data_get($normalized, 'categoryId', 0);
        $amount = $normalized['amount'];
        $title = (string) data_get($normalized, 'title', '');
        $categoryName = (string) data_get($normalized, 'categoryName', '未知分類');

        $pending = [
            'title' => $title,
            'amount' => $amount,
            'categoryId' => $categoryId,
            'unit' => $currency['unit'],
            'date' => now((string) config('app.business_timezone'))->format('Y-m-d'),
        ];

        Cache::put($this->pendingAddCacheKey($lineUserId), [
            'userId' => $userId,
            'walletId' => $walletId,
            'showUnit' => $currency['showUnit'],
            'payload' => $pending,
        ], now()->addMinutes(5));

        $this->lineWebhookJobRepository->replyConfirmTemplate(
            $replyToken,
            '請確認記帳資料',
            sprintf("%s已分析記帳資料\n分類：%s\n金額：%s\n名稱：%s\n請確認是否正確？", $this->walletHeaderLine($walletId), $categoryName, $this->addAmountText($amount, $currency['unit'], $currency['showUnit']), $title),
            '完全正確',
            '完全正確',
            '錯誤資訊',
            '錯誤資訊'
        );
    }

    /**
     * 決定這筆記帳的幣別與可用小數位：採用帳本幣別，帳本沒有設定時維持台幣。
     * 外幣帳本原本就會把「300 台幣」正確記成台幣，明寫台幣金額時要保留。
     * 台幣一律記整數，與原本的訊息和金額完全相同；其他幣別依帳本的小數位設定。
     *
     * @return array{unit:string, decimalPlaces:int, showUnit:bool}
     */
    private function resolveAddCurrency(int $walletId, string $raw): array
    {
        $wallet = $this->lineWebhookJobRepository->findWalletCurrencyById($walletId);
        $walletUnit = trim((string) ($wallet['unit'] ?? '')) ?: self::DEFAULT_UNIT;
        $unit = TwdAmountDetector::matches($raw, $walletUnit) ? self::DEFAULT_UNIT : $walletUnit;

        return [
            'unit' => $unit,
            'decimalPlaces' => $unit === self::DEFAULT_UNIT
                ? 0
                : max(0, min(self::MAX_DECIMAL_PLACES, (int) ($wallet['decimalPlaces'] ?? 0))),
            'showUnit' => $walletUnit !== self::DEFAULT_UNIT,
        ];
    }

    /**
     * 記帳回覆中的金額；只有非台幣帳本才標示幣別。
     */
    private function addAmountText(int|float $amount, string $unit, bool $showUnit): string
    {
        if (is_int($amount)) {
            $text = (string) $amount;
        } else {
            $text = rtrim(rtrim(number_format($amount, self::MAX_DECIMAL_PLACES, '.', ''), '0'), '.');
        }

        return $showUnit ? $unit.' '.$text : $text;
    }

    /**
     * 確認訊息最上方的帳本名稱行；查不到名稱時不顯示。
     * LINE confirm template 文字上限 240 字，帳本名稱截斷到 30 字避免超長。
     */
    private function walletHeaderLine(int $walletId): string
    {
        $title = trim((string) $this->lineWebhookJobRepository->findWalletTitleById($walletId));
        if ($title === '') {
            return '';
        }

        if (mb_strlen($title) > 30) {
            $title = mb_substr($title, 0, 30).'…';
        }

        return '帳本：'.$title."\n";
    }

    /**
     * 使用 AI 將使用者輸入正規化為可入庫資料。
     *
     * @param  array<int, array{id:int,name:string}>  $categories
     * @return array{categoryId:int,categoryName:string,amount:int|float,title:string}
     */
    private function normalizeAddCommandByAi(string $raw, array $categories, int $decimalPlaces): array
    {
        $amountFormat = $decimalPlaces > 0 ? sprintf('數字，最多 %d 位小數', $decimalPlaces) : '整數';
        $categoryList = collect($categories)
            ->map(static fn (array $category): string => sprintf('id=%d,name=%s', $category['id'], $category['name']))
            ->implode('; ');

        $messages = [[
            'role' => 'user',
            'content' => implode("\n", [
                '你是一個記帳分析助手，請嚴格依照格式回傳，不要有任何多餘說明。',
                '現在時間：'.now()->format('Y-m-d H:i:s'),
                '可用分類（請從中選擇最接近的一項）：'.$categoryList,
                '請分析以下內容，回傳純 JSON（不要 markdown code block）：',
                '{"categoryId":<數字>,"amount":<'.$amountFormat.'>,"title":"<名稱>"}',
                '使用者輸入：'.$raw,
            ]),
        ]];

        try {
            $response = $this->geminiService->chat($messages);
            $text = $this->extractGeminiText($response);
        } catch (Throwable $e) {
            Log::error('LineWebhookJobService normalizeAddCommandByAi failed', [
                'message' => $e->getMessage(),
                'raw' => $raw,
            ]);
            throw new RuntimeException('AI 服務暫時無法使用，請稍後再試');
        }

        if ($text === '') {
            throw new RuntimeException('AI 無回應，請稍後再試');
        }

        $normalized = trim((string) preg_replace('/```(?:json)?|```/i', '', $text));
        $parsed = json_decode($normalized, true);

        if (! is_array($parsed)) {
            throw new RuntimeException('無法解析 AI 回應，請嘗試更明確的描述，例如「午餐 120」。');
        }

        $categoryId = (int) data_get($parsed, 'categoryId', 0);
        $amount = round((float) data_get($parsed, 'amount', 0), $decimalPlaces);
        $amount = $decimalPlaces > 0 && is_finite($amount) ? $amount : (int) $amount;
        $title = trim((string) data_get($parsed, 'title', ''));

        if ($categoryId <= 0 || $amount <= 0 || $title === '') {
            throw new RuntimeException('解析結果不完整，請重新輸入。');
        }

        $matchedCategory = collect($categories)
            ->first(static fn (array $category): bool => $category['id'] === $categoryId);
        $categoryName = is_array($matchedCategory) ? (string) ($matchedCategory['name'] ?? '未知分類') : '未知分類';

        return [
            'categoryId' => $categoryId,
            'categoryName' => (string) $categoryName,
            'amount' => $amount,
            'title' => $title,
        ];
    }

    /**
     * 從 Gemini 回應取出主要文字內容。
     *
     * @param  array<string, mixed>  $response
     */
    private function extractGeminiText(array $response): string
    {
        $parts = data_get($response, 'candidates.0.content.parts', []);
        if (! is_array($parts)) {
            return '';
        }

        $text = '';
        foreach ($parts as $part) {
            if (is_array($part)) {
                $text .= (string) ($part['text'] ?? '');
            }
        }

        return trim($text);
    }

    /**
     * 使用者確認後才建立帳本明細。
     */
    private function handleConfirmAddCommand(string $lineUserId, int $userId, string $replyToken): void
    {
        $pending = Cache::pull($this->pendingAddCacheKey($lineUserId));
        if (! is_array($pending)) {
            $this->lineWebhookJobRepository->replyText($replyToken, '沒有待確認的記帳資料，請重新輸入 add 指令。');

            return;
        }

        $pendingUserId = (int) data_get($pending, 'userId', 0);
        $walletId = (int) data_get($pending, 'walletId', 0);
        /** @var array<string, mixed> $payload */
        $payload = (array) data_get($pending, 'payload', []);

        if ($pendingUserId !== $userId || $walletId <= 0 || $payload === []) {
            $this->lineWebhookJobRepository->replyText($replyToken, '待確認資料已失效，請重新輸入 add 指令。');

            return;
        }

        CreateWalletDetailJob::dispatch($userId, $walletId, $payload);
        $this->lineWebhookJobRepository->replyText(
            $replyToken,
            sprintf('已新增記帳：%s %s', (string) data_get($payload, 'title', ''), $this->addAmountText(
                data_get($payload, 'amount', 0),
                (string) data_get($payload, 'unit', self::DEFAULT_UNIT),
                (bool) data_get($pending, 'showUnit', false)
            ))
        );
    }

    /**
     * 使用者拒絕新增時清除待確認資料。
     */
    private function handleRejectAddCommand(string $lineUserId, string $replyToken): void
    {
        Cache::forget($this->pendingAddCacheKey($lineUserId));
        $this->lineWebhookJobRepository->replyText($replyToken, '已取消本次新增，請重新輸入 add <項目> <金額>。');
    }

    /**
     * 回覆帳本結算資訊。
     */
    private function handleCalculateCommand(string $lineUserId, int $userId, string $replyToken): void
    {
        $walletId = $this->connectedWalletId($lineUserId, $userId);
        if ($walletId === null) {
            $this->lineWebhookJobRepository->replyText($replyToken, '請先選擇帳本，輸入 /wallets 查看列表');

            return;
        }

        $summary = $this->lineWebhookJobRepository->getWalletCalculateSummary($walletId);
        if ($summary === null) {
            $this->lineWebhookJobRepository->replyText($replyToken, '查無此帳本，請重新選擇');

            return;
        }

        $messages = [];
        $messages[] = '帳本名稱: '.(string) data_get($summary, 'title', '');
        $messages[] = '公費總支出金額: '.$this->amountText($summary, 'public_expense_total', 'public_expense_unconverted');

        /** @var array<int, array<string, mixed>> $members */
        $members = (array) data_get($summary, 'members', []);
        foreach ($members as $member) {
            $messages[] = '帳本成員: '.(string) data_get($member, 'name', '');
            $messages[] = '帳本成員總代墊金額: '.$this->amountText($member, 'payment_total', 'payment_unconverted');
        }

        $messages[] = '總支出金額: '.$this->amountText($summary, 'total', 'total_unconverted');

        /** @var array<string, mixed> $analysis */
        $analysis = (array) data_get($summary, 'analysis', []);
        if ($analysis !== []) {
            $messages[] = '--- 帳本明細分析 ---';
            $messages[] = '支出筆數: '.(int) data_get($analysis, 'expense_count', 0);
            $messages[] = '平均每筆支出: '.(float) data_get($analysis, 'average_expense', 0);
            $messages[] = '近 30 天支出: '.$this->amountText($analysis, 'recent_30_days_total', 'recent_30_days_unconverted');

            $topCategoryName = (string) data_get($analysis, 'top_category_name', '');
            if ($topCategoryName !== '') {
                $messages[] = '最高支出分類: '.$topCategoryName.' / '.(float) data_get($analysis, 'top_category_total', 0);
            }

            $topPayerName = (string) data_get($analysis, 'top_payer_name', '');
            if ($topPayerName !== '') {
                $messages[] = '最高代墊成員: '.$topPayerName.' / '.(float) data_get($analysis, 'top_payer_total', 0);
            }

            $maxExpense = (array) data_get($analysis, 'max_expense', []);
            if ($maxExpense !== []) {
                $messages[] = '最大單筆: '.(string) data_get($maxExpense, 'title', '')
                    .' / '.(float) data_get($maxExpense, 'value', 0)
                    .' / '.(string) data_get($maxExpense, 'date', '');
            }
        }

        array_push($messages, ...(array) data_get($summary, 'currency_notes', []));
        $messages[] = '結算時間: '.now()->format('Y-m-d H:i:s');

        $this->lineWebhookJobRepository->replyText($replyToken, implode("\r\n", $messages));
    }

    /**
     * 金額文字；查不到匯率的幣別以原幣接在後面。
     *
     * @param  array<string, mixed>  $data
     */
    private function amountText(array $data, string $amountKey, string $unconvertedKey): string
    {
        return CurrencyTotal::text((float) data_get($data, $amountKey, 0), (array) data_get($data, $unconvertedKey, []));
    }

    /**
     * 取得目前連線帳本 ID。
     */
    private function connectedWalletId(string $lineUserId, int $userId): ?int
    {
        $cacheKey = $this->connectedWalletCacheKey($userId);
        $cached = Cache::get($cacheKey);
        if (is_numeric($cached)) {
            return (int) $cached;
        }

        $socialWalletId = $this->lineWebhookJobRepository->findSocialWalletIdByLineUserId($lineUserId);
        if ($socialWalletId !== null) {
            Cache::put($cacheKey, $socialWalletId, now()->addYear());
        }

        return $socialWalletId;
    }

    /**
     * 連線帳本 cache key。
     */
    private function connectedWalletCacheKey(int $userId): string
    {
        return 'line_connected_wallet_'.$userId;
    }

    /**
     * 待確認新增資料 cache key。
     */
    private function pendingAddCacheKey(string $lineUserId): string
    {
        return self::ADD_CONFIRM_CACHE_PREFIX.$lineUserId;
    }
}
