<?php

declare(strict_types=1);

namespace App\Domain\Wallet\Services;

use App\Domain\Option\Services\OptionService;
use App\Domain\Wallet\Entities\WalletDetailEntity;
use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Support\LedgerAmounts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 帳本明細換算成帳本幣別的唯一入口；任何要把明細金額相加的地方都要經過這裡。
 */
class WalletCurrencyConverter
{
    /** 換算需要的明細欄位 */
    public const DETAIL_COLUMNS = ['id', 'wallet_id', 'type', 'payment_wallet_user_id', 'symbol_operation_type_id', 'is_personal', 'value', 'unit', 'rates', 'splits'];

    /** 換算時採用的小數位上限 */
    private const MAX_DECIMAL_PLACES = 10;

    public function __construct(private OptionService $optionService) {}

    /**
     * @param  WalletEntity  $wallet  需含 id、unit、properties
     * @param  iterable<WalletDetailEntity>  $details  這次要相加的所有明細，需含 DETAIL_COLUMNS
     * @param  bool|null  $hasForeign  帳本是否含外幣；只傳部分明細時由呼叫端指定，null 代表由 $details 判斷
     * @param  bool  $quick  網頁請求用，匯率服務慢或故障時不讓使用者久等
     */
    public function amounts(WalletEntity $wallet, iterable $details, ?bool $hasForeign = null, bool $quick = false): LedgerAmounts
    {
        $unit = (string) $wallet->unit;
        $foreign = Collection::make($details)->filter(
            static fn (WalletDetailEntity $detail): bool => (string) $detail->unit !== $unit
        );
        // 只有外幣且有指定金額的明細會用到分攤人數，先一次載入避免逐筆查詢
        $foreign->filter(static fn (WalletDetailEntity $detail): bool => (bool) $detail->splits)->loadMissing('users:id');

        return new LedgerAmounts(
            $unit,
            min(self::MAX_DECIMAL_PLACES, max(0, (int) data_get($wallet->properties, 'decimalPlaces', 0))),
            $hasForeign ?? $foreign->isNotEmpty(),
            fn (): array => $this->currentRates((int) $wallet->id, $unit, $quick),
        );
    }

    /**
     * 當天匯率，與前端讀的 option/exchangeRate 同一份快取；拿不到時回空陣列，由呼叫端把外幣分開列出。
     *
     * @return array<string, float>
     */
    private function currentRates(int $walletId, string $unit, bool $quick): array
    {
        try {
            $response = $quick ? $this->optionService->quickExchangeRate($unit) : $this->optionService->exchangeRate($unit);
            $rates = array_filter((array) ($response['rates'] ?? []), 'is_numeric');
            $reason = 'empty rates';
        } catch (Throwable $exception) {
            $rates = [];
            $reason = $exception::class;
        }

        if ($rates === []) {
            Log::warning('WalletCurrencyConverter has no exchange rates', [
                'wallet_id' => $walletId,
                'unit' => $unit,
                'reason' => $reason,
            ]);
        }

        return array_map('floatval', $rates);
    }
}
