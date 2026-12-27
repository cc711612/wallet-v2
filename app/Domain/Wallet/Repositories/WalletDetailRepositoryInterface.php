<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Repositories;

use App\Domain\Wallet\Entities\WalletDetail;
use App\Domain\Wallet\Support\CurrencyTotal;

interface WalletDetailRepositoryInterface
{
    /**
     * 扣掉這筆公費支出後的餘額（帳本幣別）；$excludeDetailId 用於 update 時排除該筆明細自身的舊值。
     */
    public function publicBalanceAfterExpense(WalletDetail $expense, ?int $excludeDetailId = null): CurrencyTotal;

    /**
     * 檢查分攤成員是否都在帳本中。
     *
     * @param  array<int, int>  $walletUserIds
     */
    public function walletUsersExistInWallet(int $walletId, array $walletUserIds): bool;

    /**
     * 建立帳本明細。
     *
     * @return array<string, mixed>
     */
    public function create(WalletDetail $walletDetail): array;

    /**
     * 先清空再同步明細分攤拆帳 rows；明細不屬於該帳本時不做任何事。
     *
     * @param  array<int, array{user_id:int, value:float|int}>  $splits
     */
    public function replaceSplits(int $walletId, int $detailId, array $splits, string $unit): void;
}
