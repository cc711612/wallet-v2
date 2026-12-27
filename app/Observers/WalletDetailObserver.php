<?php

declare(strict_types=1);

namespace App\Observers;

use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletUserEntity;
use App\Jobs\NotificationFCM;

class WalletDetailObserver
{
    public function created(WalletDetailEntity $walletDetailEntity): void
    {
        if ((int) $walletDetailEntity->is_personal === 1) {
            return;
        }

        $wallet = $walletDetailEntity->wallet()->first(['id', 'title', 'unit']);
        if ($wallet === null) {
            return;
        }

        $walletUsers = WalletUserEntity::query()
            ->where('wallet_id', $walletDetailEntity->wallet_id)
            ->where('notify_enable', 1)
            ->get(['id']);

        foreach ($walletUsers as $walletUser) {
            $message = implode("\r\n", [
                '有一筆新的記帳資料',
                '帳本名稱：'.$wallet->title,
                '記帳日期：'.$walletDetailEntity->date,
                '記帳名稱：'.$walletDetailEntity->title,
                '記帳金額：'.$this->amountText($walletDetailEntity, (string) $wallet->unit),
            ]);

            // 明細建立在 DB::transaction 內，commit 後才推播，避免 rollback 後通知已送出
            NotificationFCM::dispatch((int) $walletDetailEntity->id, (int) $walletUser->id, $message)->afterCommit();
        }
    }

    /**
     * 帳本幣別維持原本的寫法；外幣才標幣別，並保留小數（12.5 英鎊不可寫成 13）。
     */
    private function amountText(WalletDetailEntity $detail, string $walletUnit): string
    {
        $value = (float) $detail->value;
        $unit = (string) ($detail->unit ?? $walletUnit);
        if ($unit === $walletUnit) {
            return number_format($value);
        }

        return $unit.' '.preg_replace('/\.?0+$/', '', number_format($value, 4));
    }

    public function updated(WalletDetailEntity $walletDetailEntity): void
    {
        // handled by WalletDetailEntity::$touches
    }
}
