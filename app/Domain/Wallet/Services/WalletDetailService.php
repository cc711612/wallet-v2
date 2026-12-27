<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Wallet\Entities\WalletDetail;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Wallet\Exceptions\WalletDetailBusinessException;
use App\Domain\Wallet\Repositories\WalletDetailQueryRepositoryInterface;
use App\Domain\Wallet\Repositories\WalletDetailRepositoryInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class WalletDetailService
{
    /**
     * @return void
     */
    public function __construct(
        private WalletDetailRepositoryInterface $walletDetailRepository,
        private WalletDetailQueryRepositoryInterface $walletDetailQueryRepository
    ) {}

    /**
     * 建立帳本明細。
     *
     * @return array<string, mixed>
     */
    public function create(WalletDetail $walletDetail): array
    {
        $this->guardPublicExpenseNotNegative($walletDetail);
        $this->guardWalletUsersValid($walletDetail);

        return $this->walletDetailRepository->create($walletDetail);
    }

    /**
     * 取得帳本明細列表。
     *
     * @return array<string, mixed>
     */
    public function index(int $walletId, ?bool $isPersonal = null, ?int $walletUserId = null): array
    {
        $wallet = $this->walletDetailQueryRepository->findWallet($walletId);
        if ($wallet === null) {
            throw new RuntimeException('系統錯誤，請重新整理');
        }

        $details = $this->walletDetailQueryRepository->listDetails($walletId, $isPersonal, $walletUserId);
        $walletUsers = $this->walletDetailQueryRepository->listWalletUsers($walletId);
        $walletUserIds = array_values(array_map(static fn (array $walletUser): int => (int) ($walletUser['id'] ?? 0), $walletUsers));

        $details = array_map(static function (array $detail) use ($walletUserIds): array {
            if (
                (int) ($detail['type'] ?? 0) === WalletDetailType::PUBLIC_EXPENSE->value
                && (($detail['payment_user_id'] ?? null) === null)
            ) {
                $detail['users'] = $walletUserIds;
            }

            return $detail;
        }, $details);

        $publicDetails = array_values(array_filter(
            $details,
            static fn (array $detail): bool => (int) ($detail['type'] ?? 0) === WalletDetailType::PUBLIC_EXPENSE->value
        ));

        $income = array_reduce(
            $publicDetails,
            static fn (float $total, array $detail): float => (int) ($detail['symbol_operation_type_id'] ?? 0) === SymbolOperationType::INCREMENT->value
                ? $total + (float) ($detail['value'] ?? 0)
                : $total,
            0.0
        );

        $expenses = array_reduce(
            $publicDetails,
            static fn (float $total, array $detail): float => (int) ($detail['symbol_operation_type_id'] ?? 0) === SymbolOperationType::DECREMENT->value
                ? $total + (float) ($detail['value'] ?? 0)
                : $total,
            0.0
        );

        $walletUser = null;
        foreach ($walletUsers as $item) {
            if ((bool) ($item['is_admin'] ?? false) === true) {
                $walletUser = $item;

                break;
            }
        }

        return [
            'wallet' => [
                'id' => (int) $wallet['id'],
                'code' => (string) $wallet['code'],
                'title' => (string) $wallet['title'],
                'status' => (int) $wallet['status'],
                'mode' => (string) $wallet['mode'],
                'unit' => (string) $wallet['unit'],
                'wallet_user' => $walletUser,
                'properties' => $wallet['properties'],
                'created_at' => (string) ($wallet['created_at'] ?? ''),
                'updated_at' => (string) ($wallet['updated_at'] ?? ''),
                'details' => $details,
                'wallet_users' => $walletUsers,
                'total' => ['income' => $income, 'expenses' => $expenses],
            ],
        ];
    }

    /**
     * 取得單筆帳本明細。
     *
     * @return array<string, mixed>
     */
    public function show(int $walletId, int $detailId, int $walletUserId): array
    {
        $detail = $this->findVisibleDetail($walletId, $detailId, $walletUserId);
        if ($detail === null) {
            throw new RuntimeException('參數有誤');
        }

        return [
            'wallet' => [
                'id' => $walletId,
                'wallet_detail' => $detail,
            ],
        ];
    }

    /**
     * 更新帳本明細。
     */
    public function update(WalletDetail $walletDetail, int $detailId): void
    {
        if ($this->findVisibleDetail($walletDetail->walletId(), $detailId, $walletDetail->walletUserId()) === null) {
            throw new WalletDetailBusinessException('參數有誤');
        }

        $this->guardPublicExpenseNotNegative($walletDetail, $detailId);
        $this->guardWalletUsersValid($walletDetail);

        $attributes = $walletDetail->toPersistenceAttributes();

        /** @var array<int, array{user_id:int, value:float|int}> $splits */
        $splits = $walletDetail->splits();

        DB::transaction(function () use ($walletDetail, $detailId, $attributes, $splits): void {
            $this->walletDetailQueryRepository->updateDetail($walletDetail->walletId(), $detailId, [
                'type' => $attributes['type'],
                'payment_wallet_user_id' => $attributes['payment_wallet_user_id'],
                'title' => $attributes['title'],
                'symbol_operation_type_id' => $attributes['symbol_operation_type_id'],
                'select_all' => (int) ((bool) $attributes['select_all']),
                'is_personal' => (int) ((bool) $attributes['is_personal']),
                'value' => $attributes['value'],
                'unit' => $attributes['unit'],
                'rates' => $attributes['rates'],
                'date' => $attributes['date'],
                'note' => $attributes['note'],
                'category_id' => $attributes['category_id'],
                'updated_by' => $attributes['updated_by'],
                'splits' => json_encode($splits),
            ]);

            /** @var array<int, int> $users */
            $users = array_values(array_unique(array_map('intval', (array) ($attributes['users'] ?? []))));
            if ((bool) ($attributes['select_all'] ?? false) === true) {
                $users = array_values(array_map(
                    static fn (array $walletUser): int => (int) ($walletUser['id'] ?? 0),
                    $this->walletDetailQueryRepository->listWalletUsers($walletDetail->walletId())
                ));
            }

            $this->walletDetailQueryRepository->replaceDetailUsers($walletDetail->walletId(), $detailId, $users);

            $this->walletDetailRepository->replaceSplits($walletDetail->walletId(), $detailId, $splits, (string) ($attributes['unit'] ?? 'TWD'));
        });
    }

    /**
     * 刪除帳本明細（建立者或 admin 才可刪除；個人明細只有建立者可刪除）。
     */
    public function destroy(int $walletId, int $detailId, int $walletUserId, bool $isAdmin): void
    {
        $detail = $this->findVisibleDetail($walletId, $detailId, $walletUserId);
        if ($detail === null) {
            throw new RuntimeException('參數有誤');
        }

        if (! $isAdmin && (int) ($detail['created_by'] ?? 0) !== $walletUserId) {
            throw new RuntimeException('非admin');
        }

        $this->walletDetailQueryRepository->deleteDetail($walletId, $detailId);
    }

    /**
     * 結帳帳本明細。
     *
     * @param  array<int, int>  $detailIds
     */
    public function checkout(int $walletId, array $detailIds, int $walletUserId): void
    {
        if ($detailIds === []) {
            return;
        }

        $this->walletDetailQueryRepository->checkout($walletId, $detailIds, $walletUserId);
    }

    /**
     * 取消結帳帳本明細。
     */
    public function uncheckout(int $walletId, string $checkoutAt, int $walletUserId): void
    {
        $this->walletDetailQueryRepository->uncheckout($walletId, $checkoutAt, $walletUserId);
    }

    /**
     * 取得該成員看得到的明細；別人的個人明細視同不存在，避免洩漏該筆明細是否存在。
     *
     * @return array<string, mixed>|null
     */
    private function findVisibleDetail(int $walletId, int $detailId, int $walletUserId): ?array
    {
        $detail = $this->walletDetailQueryRepository->findDetail($walletId, $detailId);
        if ($detail === null || ! (bool) ($detail['is_personal'] ?? false)) {
            return $detail;
        }

        return $walletUserId > 0 && (int) ($detail['created_by'] ?? 0) === $walletUserId ? $detail : null;
    }

    /**
     * 檢查公費扣款後不可為負數。
     */
    private function guardPublicExpenseNotNegative(WalletDetail $walletDetail, ?int $excludeDetailId = null): void
    {
        if (
            $walletDetail->type() !== WalletDetailType::PUBLIC_EXPENSE->value
            || $walletDetail->symbolOperationTypeId() !== SymbolOperationType::DECREMENT->value
        ) {
            return;
        }

        // update 時排除該筆明細自身，避免舊值與新值重複扣除
        $walletBalance = $this->walletDetailRepository->getWalletBalance($walletDetail->walletId(), $excludeDetailId);
        $nextBalance = $walletBalance - $walletDetail->value();
        if ($nextBalance < 0) {
            throw new WalletDetailBusinessException('公費結算金額不得為負數');
        }
    }

    /**
     * 檢查分攤成員皆屬於帳本成員。
     */
    private function guardWalletUsersValid(WalletDetail $walletDetail): void
    {
        // 分攤拆帳的成員也必須屬於該帳本（公費、全選同樣要驗）
        $splitUserIds = array_values(array_unique(array_map(
            static fn (array $split): int => (int) ($split['user_id'] ?? 0),
            $walletDetail->splits()
        )));
        if ($splitUserIds !== [] && ! $this->walletDetailRepository->walletUsersExistInWallet($walletDetail->walletId(), $splitUserIds)) {
            throw new WalletDetailBusinessException('分攤成員有誤');
        }

        if ($walletDetail->type() === WalletDetailType::PUBLIC_EXPENSE->value || $walletDetail->selectAll()) {
            return;
        }

        $walletUserIds = $walletDetail->users();
        if ($walletUserIds === []) {
            throw new WalletDetailBusinessException('分攤成員有誤');
        }

        $exists = $this->walletDetailRepository->walletUsersExistInWallet($walletDetail->walletId(), $walletUserIds);
        if (! $exists) {
            throw new WalletDetailBusinessException('分攤成員有誤');
        }
    }
}
