<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Eloquent\Repositories;

use App\Domain\Wallet\Entities\WalletDetail;
use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletDetailSplitEntity;
use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Entities\WalletUserEntity;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Wallet\Repositories\WalletDetailRepositoryInterface;
use App\Domain\Wallet\Services\WalletCurrencyConverter;
use App\Domain\Wallet\Support\CurrencyTotal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class WalletDetailRepository implements WalletDetailRepositoryInterface
{
    public function __construct(private WalletCurrencyConverter $currencyConverter) {}

    /**
     * 扣掉這筆公費支出後的餘額（帳本幣別）；$excludeDetailId 用於 update 時排除該筆明細自身的舊值。
     */
    public function publicBalanceAfterExpense(WalletDetail $expense, ?int $excludeDetailId = null): CurrencyTotal
    {
        $walletId = $expense->walletId();
        $wallet = WalletEntity::query()->withTrashed()->whereKey($walletId)->firstOrFail(['id', 'unit', 'properties']);

        $publicDetails = WalletDetailEntity::query()
            ->where('wallet_id', $walletId)
            ->where('type', WalletDetailType::PUBLIC_EXPENSE->value)
            ->when($excludeDetailId !== null, static fn ($query) => $query->where('id', '!=', $excludeDetailId))
            ->get(WalletCurrencyConverter::DETAIL_COLUMNS);

        $candidate = (new WalletDetailEntity)->fill($expense->toPersistenceAttributes());
        $candidate->setRelation('users', WalletUserEntity::query()
            ->where('wallet_id', $walletId)
            ->when(! $expense->selectAll(), static fn ($query) => $query->whereIn('id', $expense->users()))
            ->get(['id']));

        // 是否要換算、進位與明細列表 API 同一標準（整本帳本的非個人明細），餘額才會和前端首頁一致
        $hasForeign = $candidate->unit !== $wallet->unit || WalletDetailEntity::query()
            ->where('wallet_id', $walletId)
            ->where('is_personal', 0)
            ->where('unit', '!=', (string) $wallet->unit)
            ->when($excludeDetailId !== null, static fn ($query) => $query->where('id', '!=', $excludeDetailId))
            ->exists();

        return $this->currencyConverter
            ->amounts($wallet, $publicDetails->concat([$candidate]), $hasForeign, quick: true)
            ->net(
                $publicDetails->where('symbol_operation_type_id', SymbolOperationType::INCREMENT->value),
                $publicDetails->where('symbol_operation_type_id', SymbolOperationType::DECREMENT->value)->concat([$candidate]),
            );
    }

    /**
     * 檢查分攤成員是否都在帳本中。
     *
     * @param  array<int, int>  $walletUserIds
     */
    public function walletUsersExistInWallet(int $walletId, array $walletUserIds): bool
    {
        if ($walletUserIds === []) {
            return false;
        }

        $count = WalletUserEntity::query()
            ->where('wallet_id', $walletId)
            ->whereIn('id', $walletUserIds)
            ->count();

        return $count === count($walletUserIds);
    }

    /**
     * 建立帳本明細與關聯資料。
     *
     * @return array<string, mixed>
     */
    public function create(WalletDetail $walletDetail): array
    {
        /** @var Carbon $now */
        $now = now();

        /** @var array<string, mixed> $attributes */
        $attributes = $walletDetail->toPersistenceAttributes();

        // Model::withoutTouching() 回傳 void，id 需以參考帶出（否則 create() 一律回傳空陣列）
        $detailId = 0;
        WalletDetailEntity::withoutTouching(function () use ($attributes, $now, &$detailId): void {
            WalletEntity::withoutTouching(function () use ($attributes, $now, &$detailId): void {
                $detailId = DB::transaction(function () use ($attributes, $now): int {
                    /** @var array<int, int> $users */
                    $users = array_values(array_unique(array_map('intval', $attributes['users'] ?? [])));

                    if ((bool) ($attributes['select_all'] ?? false) === true) {
                        $users = WalletUserEntity::query()
                            ->where('wallet_id', (int) $attributes['wallet_id'])
                            ->pluck('id')
                            ->map(static fn ($id): int => (int) $id)
                            ->values()
                            ->all();
                    }

                    /** @var array<int, array{user_id:int, value:float|int}> $splits */
                    $splits = is_array($attributes['splits'] ?? null) ? $attributes['splits'] : [];

                    $insertPayload = [
                        'wallet_id' => $attributes['wallet_id'],
                        'category_id' => $attributes['category_id'] ?? null,
                        'type' => $attributes['type'],
                        'payment_wallet_user_id' => $attributes['payment_wallet_user_id'] ?? null,
                        'title' => $attributes['title'],
                        'symbol_operation_type_id' => $attributes['symbol_operation_type_id'],
                        'select_all' => (int) ($attributes['select_all'] ? 1 : 0),
                        'is_personal' => (int) ($attributes['is_personal'] ? 1 : 0),
                        'value' => $attributes['value'],
                        'unit' => $attributes['unit'],
                        'rates' => $attributes['rates'] ?? null,
                        'date' => $attributes['date'],
                        'note' => $attributes['note'] ?? null,
                        'splits' => $splits,
                        'created_by' => $attributes['created_by'] ?? null,
                        'updated_by' => $attributes['updated_by'] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    /** @var WalletDetailEntity $entity */
                    $entity = WalletDetailEntity::query()->create($insertPayload);
                    $id = (int) $entity->id;

                    $entity->users()->sync($users);

                    if ($splits !== []) {
                        $splitRows = array_map(
                            static fn (array $split): array => [
                                'wallet_detail_id' => $id,
                                'wallet_user_id' => (int) $split['user_id'],
                                'unit' => (string) ($attributes['unit'] ?? 'TWD'),
                                'value' => (float) $split['value'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ],
                            $splits
                        );

                        WalletDetailSplitEntity::query()->insert($splitRows);
                    }

                    return $id;
                });
            });
        });

        /** @var WalletDetailEntity|null $record */
        $record = WalletDetailEntity::query()->where('id', $detailId)->first([
            'id',
            'wallet_id',
            'title',
            'value',
            'type',
            'symbol_operation_type_id',
            'created_at',
        ]);

        /** @var array<string, mixed> $created */
        $created = $record ? $record->toArray() : [];

        return $created;
    }

    /**
     * 先清空再同步明細分攤拆帳 rows；明細不屬於該帳本時不做任何事。
     *
     * @param  array<int, array{user_id:int, value:float|int}>  $splits
     */
    public function replaceSplits(int $walletId, int $detailId, array $splits, string $unit): void
    {
        $belongsToWallet = WalletDetailEntity::query()->where('wallet_id', $walletId)->whereKey($detailId)->exists();
        if (! $belongsToWallet) {
            return;
        }

        WalletDetailSplitEntity::query()->where('wallet_detail_id', $detailId)->delete();

        if ($splits === []) {
            return;
        }

        /** @var Carbon $now */
        $now = now();

        $splitRows = array_map(
            static fn (array $split): array => [
                'wallet_detail_id' => $detailId,
                'wallet_user_id' => (int) $split['user_id'],
                'unit' => $unit,
                'value' => (float) $split['value'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $splits
        );

        WalletDetailSplitEntity::query()->insert($splitRows);
    }
}
