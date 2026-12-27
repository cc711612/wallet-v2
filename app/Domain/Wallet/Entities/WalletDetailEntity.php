<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Entities;

use App\Domain\ExchangeRate\Entities\ExchangeRateEntity;
use App\Domain\Option\Entities\CategoryEntity;
use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WalletDetailEntity extends Model
{
    use SoftDeletes;

    /** @var array<int, string> */
    protected $touches = ['wallet'];

    /** @var string */
    protected $table = 'wallet_details';

    /** @var array<int, string> */
    protected $fillable = [
        'wallet_id',
        'category_id',
        'type',
        'payment_wallet_user_id',
        'title',
        'symbol_operation_type_id',
        'select_all',
        'is_personal',
        'value',
        'unit',
        'rates',
        'date',
        'note',
        'splits',
        'checkout_at',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    /** @var array<int, string> */
    protected $casts = [
        'splits' => 'json',
        'select_all' => 'boolean',
        'is_personal' => 'boolean',
    ];

    /**
     * 只留下該帳本成員看得到的明細：公開明細＋自己建立的個人明細（帳本管理員也不例外）。
     * 拿不到成員身分（$walletUserId <= 0）時，不含任何個人明細。
     *
     * @param  Builder<WalletDetailEntity>  $query
     */
    public function scopeVisibleTo(Builder $query, int $walletUserId): void
    {
        $query->where(static function (Builder $visible) use ($walletUserId): void {
            $visible->where('is_personal', 0);
            if ($walletUserId > 0) {
                $visible->orWhere('created_by', $walletUserId);
            }
        });
    }

    /**
     * 是否由公費支出：「減少公費」的紀錄，或付款人是公費（沒有付款成員）的一般消費。
     * 兩者是不同的明細，不會重複；公費收入減去這些支出，就是前端結算視窗的「目前公費餘額」。
     */
    public function isPaidByPublicFund(): bool
    {
        if ((int) $this->symbol_operation_type_id !== SymbolOperationType::DECREMENT->value) {
            return false;
        }

        return (int) $this->type === WalletDetailType::PUBLIC_EXPENSE->value
            || ((int) $this->type === WalletDetailType::GENERAL_EXPENSE->value && ! $this->payment_wallet_user_id);
    }

    /**
     * 取得分攤成員關聯。
     *
     * @return BelongsToMany<WalletUserEntity, WalletDetailEntity>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(WalletUserEntity::class, 'wallet_detail_wallet_user', 'wallet_detail_id', 'wallet_user_id');
    }

    /**
     * 舊版相容命名：分攤成員。
     *
     * @return BelongsToMany<WalletUserEntity, WalletDetailEntity>
     */
    public function wallet_users(): BelongsToMany
    {
        return $this->belongsToMany(
            WalletUserEntity::class,
            'wallet_detail_wallet_user',
            'wallet_detail_id',
            'wallet_user_id'
        );
    }

    /**
     * @return BelongsTo<WalletEntity, WalletDetailEntity>
     */
    public function wallet(): BelongsTo
    {
        return $this->belongsTo(WalletEntity::class, 'wallet_id');
    }

    /**
     * @return BelongsTo<CategoryEntity, WalletDetailEntity>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CategoryEntity::class, 'category_id');
    }

    /**
     * 付款人。
     *
     * @return BelongsTo<WalletUserEntity, WalletDetailEntity>
     */
    public function payment_user(): BelongsTo
    {
        return $this->belongsTo(WalletUserEntity::class, 'payment_wallet_user_id', 'id');
    }

    /**
     * 建立者。
     *
     * @return BelongsTo<WalletUserEntity, WalletDetailEntity>
     */
    public function created_user(): BelongsTo
    {
        return $this->belongsTo(WalletUserEntity::class, 'created_by', 'id');
    }

    /**
     * 取得明細拆分資料。
     *
     * @return HasMany<WalletDetailSplitEntity, WalletDetailEntity>
     */
    public function splitRows(): HasMany
    {
        return $this->hasMany(WalletDetailSplitEntity::class, 'wallet_detail_id', 'id');
    }

    /**
     * 舊版相容命名：明細拆分。
     *
     * @return HasMany<WalletDetailSplitEntity, WalletDetailEntity>
     */
    public function wallet_detail_splits(): HasMany
    {
        return $this->hasMany(WalletDetailSplitEntity::class, 'wallet_detail_id', 'id');
    }

    /**
     * 明細日期對應匯率清單。
     *
     * @return \\Illuminate\\Database\\Eloquent\\Collection<int, ExchangeRateEntity>
     */
    public function exchange_rates()
    {
        if ($this->created_at === null) {
            return ExchangeRateEntity::query()->whereRaw('1 = 0')->get();
        }

        return ExchangeRateEntity::query()
            ->whereDate('date', '=', $this->created_at->format('Y-m-d'))
            ->get();
    }
}
