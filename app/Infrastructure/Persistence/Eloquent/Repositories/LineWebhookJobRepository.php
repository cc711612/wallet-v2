<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Repositories;

use App\Domain\Option\Entities\CategoryEntity;
use App\Domain\Social\Entities\SocialEntity;
use App\Domain\Social\Enums\SocialTypeEnum;
use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Entities\WalletUserEntity;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Wallet\Services\WalletCurrencyConverter;
use App\Domain\Webhook\Repositories\LineWebhookJobRepositoryInterface;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class LineWebhookJobRepository implements LineWebhookJobRepositoryInterface
{
    public function __construct(private WalletCurrencyConverter $currencyConverter) {}

    /**
     * 啟動 LINE loading 動畫。
     */
    public function startLoading(string $lineUserId): void
    {
        $token = (string) config('bot.line.access_token', '');
        if ($token === '' || $lineUserId === '') {
            return;
        }

        Http::timeout(5)
            ->withToken($token)
            ->post('https://api.line.me/v2/bot/chat/loading/start', [
                'chatId' => $lineUserId,
                'loadingSeconds' => 5,
            ]);
    }

    /**
     * 回覆純文字訊息。
     */
    public function replyText(string $replyToken, string $message): void
    {
        $token = (string) config('bot.line.access_token', '');
        if ($token === '' || $replyToken === '') {
            return;
        }

        Http::timeout(10)
            ->withToken($token)
            ->post('https://api.line.me/v2/bot/message/reply', [
                'replyToken' => $replyToken,
                'messages' => [[
                    'type' => 'text',
                    'text' => $message,
                ]],
            ]);
    }

    /**
     * 回覆 Confirm Template 訊息。
     */
    public function replyConfirmTemplate(
        string $replyToken,
        string $altText,
        string $promptText,
        string $confirmLabel,
        string $confirmText,
        string $rejectLabel,
        string $rejectText
    ): void {
        $token = (string) config('bot.line.access_token', '');
        if ($token === '' || $replyToken === '') {
            return;
        }

        Http::timeout(10)
            ->withToken($token)
            ->post('https://api.line.me/v2/bot/message/reply', [
                'replyToken' => $replyToken,
                'messages' => [[
                    'type' => 'template',
                    'altText' => $altText,
                    'template' => [
                        'type' => 'confirm',
                        'text' => $promptText,
                        'actions' => [
                            [
                                'type' => 'message',
                                'label' => $confirmLabel,
                                'text' => $confirmText,
                            ],
                            [
                                'type' => 'message',
                                'label' => $rejectLabel,
                                'text' => $rejectText,
                            ],
                        ],
                    ],
                ]],
            ]);
    }

    /**
     * 回覆帳本選擇的 Carousel Template。
     *
     * @param  array<int, array<string, mixed>>  $wallets
     */
    public function replyWalletSelectionTemplate(string $replyToken, array $wallets): void
    {
        $token = (string) config('bot.line.access_token', '');
        if ($token === '' || $replyToken === '' || $wallets === []) {
            return;
        }

        $columns = [];
        foreach (array_slice($wallets, 0, 10) as $wallet) {
            $title = mb_substr((string) ($wallet['title'] ?? '帳本'), 0, 40);
            $code = (string) ($wallet['code'] ?? '');
            if ($code === '') {
                continue;
            }

            $columns[] = [
                'title' => $title,
                'text' => '代碼: '.$code,
                'actions' => [[
                    'type' => 'message',
                    'label' => '選擇此帳本',
                    'text' => '/selected '.$code,
                ]],
            ];
        }

        if ($columns === []) {
            return;
        }

        Http::timeout(10)
            ->withToken($token)
            ->post('https://api.line.me/v2/bot/message/reply', [
                'replyToken' => $replyToken,
                'messages' => [[
                    'type' => 'template',
                    'altText' => '請選擇帳本',
                    'template' => [
                        'type' => 'carousel',
                        'columns' => $columns,
                    ],
                ]],
            ]);
    }

    /**
     * 依 LINE userId 查詢系統 userId。
     */
    public function findUserIdByLineUserId(string $lineUserId): ?int
    {
        $social = SocialEntity::query()
            ->where('social_type', SocialTypeEnum::SOCIAL_TYPE_LINE->value)
            ->where('social_type_value', $lineUserId)
            ->with(['users' => function ($query) {
                $query->select('users.id');
            }])
            ->first(['id']);

        if ($social === null || $social->users->isEmpty()) {
            return null;
        }

        return $social->users->first()->id;
    }

    /**
     * 取得使用者可存取帳本清單。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listWalletsByUserId(int $userId): array
    {
        $guestWalletIds = WalletUserEntity::query()
            ->where('user_id', $userId)
            ->pluck('wallet_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return WalletEntity::query()
            ->where(function ($query) use ($guestWalletIds, $userId): void {
                $query->where('user_id', $userId)
                    ->orWhereIn('id', $guestWalletIds ?: [0]);
            })
            ->orderByDesc('updated_at')
            ->get(['id', 'title', 'code'])
            ->map(static fn (WalletEntity $wallet): array => $wallet->toArray())
            ->values()
            ->all();
    }

    /**
     * 以帳本代碼查詢使用者可選擇帳本。
     *
     * @return array<string, mixed>|null
     */
    public function findWalletByCodeForUser(int $userId, string $code): ?array
    {
        $wallet = WalletEntity::query()->where('code', $code)->first(['id', 'title', 'code', 'user_id']);
        if ($wallet === null) {
            return null;
        }

        $belongsToUser = (int) $wallet->user_id === $userId
            || WalletUserEntity::query()->where('wallet_id', (int) $wallet->id)->where('user_id', $userId)->exists();

        return $belongsToUser ? $wallet->toArray() : null;
    }

    /**
     * 以帳本 ID 取得帳本名稱。
     */
    public function findWalletTitleById(int $walletId): ?string
    {
        $title = WalletEntity::query()->whereKey($walletId)->value('title');

        return $title === null ? null : (string) $title;
    }

    /**
     * 以帳本 ID 取得帳本幣別與小數位設定。
     *
     * @return array{unit:string, decimalPlaces:int}|null
     */
    public function findWalletCurrencyById(int $walletId): ?array
    {
        $wallet = WalletEntity::query()->whereKey($walletId)->first(['id', 'unit', 'properties']);

        return $wallet === null ? null : [
            'unit' => (string) $wallet->unit,
            'decimalPlaces' => (int) data_get($wallet->properties, 'decimalPlaces', 0),
        ];
    }

    /**
     * 更新 LINE social 綁定的帳本 ID。
     */
    public function updateSocialWalletIdByLineUserId(string $lineUserId, int $walletId): void
    {
        SocialEntity::query()
            ->where('social_type', SocialTypeEnum::SOCIAL_TYPE_LINE->value)
            ->where('social_type_value', $lineUserId)
            ->update(['wallet_id' => $walletId]);
    }

    /**
     * 查詢 LINE social 綁定帳本 ID。
     */
    public function findSocialWalletIdByLineUserId(string $lineUserId): ?int
    {
        $walletId = SocialEntity::query()
            ->where('social_type', SocialTypeEnum::SOCIAL_TYPE_LINE->value)
            ->where('social_type_value', $lineUserId)
            ->value('wallet_id');

        return $walletId === null ? null : (int) $walletId;
    }

    /**
     * 依 userIds 查詢已綁定 LINE userIds。
     *
     * @param  array<int, int>  $userIds
     * @return array<int, string>
     */
    public function listLineUserIdsByUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return SocialEntity::query()
            ->where('social_type', SocialTypeEnum::SOCIAL_TYPE_LINE->value)
            ->whereHas('users', function ($query) use ($userIds) {
                $query->whereIn('users.id', $userIds);
            })
            ->with(['users' => function ($query) use ($userIds) {
                $query->whereIn('users.id', $userIds)->select('users.id');
            }])
            ->get(['social_type_value'])
            ->map(static fn (SocialEntity $social): string => $social->social_type_value)
            ->filter(static fn (string $id): bool => $id !== '')
            ->values()
            ->all();
    }

    /**
     * 取得第一筆分類 ID。
     */
    public function firstCategoryId(): ?int
    {
        $id = CategoryEntity::query()->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * 取得分類清單（供 AI 提示詞使用）。
     *
     * @return array<int, array{id:int,name:string}>
     */
    public function listCategories(): array
    {
        return CategoryEntity::query()
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (CategoryEntity $category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
            ])
            ->values()
            ->all();
    }

    /**
     * 取得帳本結算摘要（供 LINE 結算訊息使用）。
     *
     * @return array<string, mixed>|null
     */
    public function getWalletCalculateSummary(int $walletId): ?array
    {
        $wallet = WalletEntity::query()
            ->with([
                'wallet_details:id,wallet_id,category_id,type,payment_wallet_user_id,title,symbol_operation_type_id,is_personal,value,unit,rates,splits,date',
                'wallet_details.category:id,name',
                'wallet_users:id,wallet_id,name',
            ])
            ->where('id', $walletId)
            ->first(['id', 'title', 'unit', 'properties']);

        if ($wallet === null) {
            return null;
        }

        $walletDetails = $wallet->wallet_details;
        $walletUsers = $wallet->wallet_users;
        $amounts = $this->currencyConverter->amounts($wallet, $walletDetails);
        [$hiddenDetails, $walletDetails] = $walletDetails->partition($amounts->isWithheld(...));
        $expenseDetails = $walletDetails->where('symbol_operation_type_id', SymbolOperationType::DECREMENT->value)->values();

        $publicDetails = $walletDetails->filter(static fn (WalletDetailEntity $detail): bool => $detail->isPaidByPublicFund());
        $publicExpense = $amounts->sum($publicDetails);

        $privateByPaymentUser = $walletDetails
            ->where('type', WalletDetailType::GENERAL_EXPENSE->value)
            ->where('symbol_operation_type_id', SymbolOperationType::DECREMENT->value)
            ->groupBy('payment_wallet_user_id');

        $memberRows = [];
        $countedDetails = $publicDetails;
        foreach ($walletUsers as $walletUser) {
            $memberDetails = $privateByPaymentUser->get($walletUser->id, collect());
            $memberTotal = $amounts->sum($memberDetails);
            $countedDetails = $countedDetails->concat($memberDetails);

            $memberRows[] = [
                'name' => (string) $walletUser->name,
                'payment_total' => $memberTotal->amount,
                'payment_unconverted' => $memberTotal->unconverted,
            ];
        }
        $total = $amounts->sum($countedDetails);

        // 平均與排行只能比較同一幣別，查不到匯率的明細不列入
        $comparableDetails = $expenseDetails
            ->filter(static fn (WalletDetailEntity $detail): bool => $amounts->amountOf($detail) !== null)
            ->values();
        $averageExpense = $comparableDetails->isNotEmpty()
            ? round($amounts->sum($comparableDetails)->amount / $comparableDetails->count(), 2)
            : 0.0;
        $topPayer = collect($memberRows)
            ->sortByDesc('payment_total')
            ->first();

        $topCategory = $comparableDetails
            ->groupBy('category_id')
            ->map(function ($details) use ($amounts): array {
                $first = $details->first();

                return [
                    'name' => (string) data_get($first, 'category.name', '未分類'),
                    'total' => $amounts->sum($details)->amount,
                ];
            })
            ->sortByDesc('total')
            ->first();

        // 會顯示單筆明細的名稱與日期，個人明細只有本人能看，不可出現在結算訊息
        $maxExpenseDetail = $comparableDetails->where('is_personal', false)
            ->sortByDesc(static fn (WalletDetailEntity $detail): ?float => $amounts->amountOf($detail))
            ->first();
        $maxExpense = [
            'title' => (string) data_get($maxExpenseDetail, 'title', ''),
            'value' => $maxExpenseDetail === null ? 0.0 : (float) $amounts->amountOf($maxExpenseDetail),
            'date' => (string) data_get($maxExpenseDetail, 'date', ''),
        ];

        $recent30DaysTotal = $amounts->sum($expenseDetails
            ->filter(static function ($detail): bool {
                $date = data_get($detail, 'date');
                if (! is_string($date) || $date === '') {
                    return false;
                }

                try {
                    return Carbon::parse($date)->greaterThanOrEqualTo(now()->subDays(30)->startOfDay());
                } catch (\Throwable) {
                    return false;
                }
            }));

        $unconvertedUnits = array_keys($amounts->sum($expenseDetails)->unconverted);
        $currencyNotes = $amounts->notes($unconvertedUnits);
        if ($unconvertedUnits !== []) {
            $currencyNotes[] = '平均與排行未計入上述幣別';
        }
        if ($hiddenDetails->isNotEmpty()) {
            $currencyNotes[] = '部分個人明細查不到匯率，未計入';
        }

        return [
            'title' => (string) $wallet->title,
            'public_expense_total' => $publicExpense->amount,
            'public_expense_unconverted' => $publicExpense->unconverted,
            'members' => $memberRows,
            'total' => $total->amount,
            'total_unconverted' => $total->unconverted,
            'currency_notes' => $currencyNotes,
            'analysis' => [
                'expense_count' => $expenseDetails->count(),
                'average_expense' => $averageExpense,
                'recent_30_days_total' => $recent30DaysTotal->amount,
                'recent_30_days_unconverted' => $recent30DaysTotal->unconverted,
                'top_payer_name' => (string) data_get($topPayer, 'name', ''),
                'top_payer_total' => (float) data_get($topPayer, 'payment_total', 0),
                'top_category_name' => (string) data_get($topCategory, 'name', ''),
                'top_category_total' => (float) data_get($topCategory, 'total', 0),
                'max_expense' => $maxExpense,
            ],
        ];
    }
}
