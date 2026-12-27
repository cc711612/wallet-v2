<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Notification\Services\NotificationJobService;
use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Entities\WalletUserEntity;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Wallet\Services\WalletCurrencyConverter;
use App\Jobs\NotificationFCM;
use Illuminate\Console\Command;

class AutoCalculateWalletCommand extends Command
{
    protected $signature = 'command:auto_calculate_wallet';

    protected $description = 'Auto calculate monthly wallet settlement';

    public function __construct(private WalletCurrencyConverter $currencyConverter)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $userId = (int) config('wallet.auto_wallet.user_id');
        // 帳本月份、結算時間、冪等批次都以業務時區（台灣）計算
        $now = now((string) config('app.business_timezone'));
        $title = $now->copy()->startOfMonth()->subMonth()->format('Y.m');

        $wallet = WalletEntity::query()->where('user_id', $userId)->where('title', $title)->first(['id', 'title', 'unit', 'properties']);
        if ($wallet === null) {
            $this->info("No wallet found for {$title}, skip.");

            return self::SUCCESS;
        }

        $walletDetails = WalletDetailEntity::query()
            ->where('wallet_id', (int) $wallet->id)
            ->where('is_personal', 0)
            ->get(WalletCurrencyConverter::DETAIL_COLUMNS);
        $amounts = $this->currencyConverter->amounts($wallet, $walletDetails);

        $messages = ['帳本名稱: '.(string) $wallet->title];
        $counted = collect();

        $publicDetails = $walletDetails
            ->where('type', WalletDetailType::PUBLIC_EXPENSE->value)
            ->where('symbol_operation_type_id', SymbolOperationType::DECREMENT->value);
        $counted = $counted->concat($publicDetails);
        $messages[] = '公費總支出金額: '.$amounts->sum($publicDetails);

        $walletUsers = WalletUserEntity::query()
            ->where('wallet_id', (int) $wallet->id)
            ->get(['id', 'notify_enable', 'name']);

        foreach ($walletUsers as $walletUser) {
            $messages[] = '帳本成員: '.(string) $walletUser->name;
            $paidDetails = $walletDetails
                ->where('type', WalletDetailType::GENERAL_EXPENSE->value)
                ->where('payment_wallet_user_id', (int) $walletUser->id)
                ->where('symbol_operation_type_id', SymbolOperationType::DECREMENT->value);
            $counted = $counted->concat($paidDetails);
            $messages[] = '帳本成員總代墊金額: '.$amounts->sum($paidDetails);
        }

        $total = $amounts->sum($counted);
        $messages[] = '總支出金額: '.$total;
        array_push($messages, ...$amounts->notes(array_keys($total->unconverted)));
        $messages[] = '結算時間: '.$now->format('Y-m-d H:i:s');

        $message = implode("\r\n", $messages);

        $walletUsers = $walletUsers->where('notify_enable', 1)->values();
        // notify v2 冪等批次：同一帳本同一天的結算推播只送一次（同日重跑會被 notify 以 409 擋下）
        $batch = $now->format('Ymd');

        foreach ($walletUsers as $walletUser) {
            NotificationFCM::dispatch(
                (int) $wallet->id,
                (int) $walletUser->id,
                $message,
                NotificationJobService::autoCalculateIdempotencyKey((int) $wallet->id, $batch, (int) $walletUser->id),
            );
        }

        $this->info('Auto calculate wallet executed.');

        return self::SUCCESS;
    }
}
