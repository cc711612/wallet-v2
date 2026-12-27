<?php

declare(strict_types=1);

namespace App\Domain\Option\Services;

use App\Domain\Option\Repositories\OptionServiceRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class OptionService
{
    /** @var array<int, string> */
    private array $options = [
        'TWD', 'AED', 'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'ARS', 'AUD', 'AWG', 'AZN', 'BAM', 'BBD', 'BDT', 'BGN', 'BHD', 'BIF', 'BMD',
        'BND', 'BOB', 'BRL', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CAD', 'CDF', 'CHF', 'CLP', 'CNY', 'COP', 'CRC', 'CUP', 'CVE', 'CZK',
        'DJF', 'DKK', 'DOP', 'DZD', 'EGP', 'ERN', 'ETB', 'EUR', 'FJD', 'FKP', 'FOK', 'GBP', 'GEL', 'GGP', 'GHS', 'GIP', 'GMD', 'GNF',
        'GTQ', 'GYD', 'HKD', 'HNL', 'HRK', 'HTG', 'HUF', 'IDR', 'ILS', 'IMP', 'INR', 'IQD', 'IRR', 'ISK', 'JEP', 'JMD', 'JOD', 'JPY',
        'KES', 'KGS', 'KHR', 'KID', 'KMF', 'KRW', 'KWD', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR', 'LRD', 'LSL', 'LYD', 'MAD', 'MDL', 'MGA',
        'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR', 'MWK', 'MXN', 'MYR', 'MZN', 'NAD', 'NGN', 'NIO', 'NOK', 'NPR', 'NZD', 'OMR',
        'PAB', 'PEN', 'PGK', 'PHP', 'PKR', 'PLN', 'PYG', 'QAR', 'RON', 'RSD', 'RUB', 'RWF', 'SAR', 'SBD', 'SCR', 'SDG', 'SEK', 'SGD',
        'SHP', 'SLE', 'SLL', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL', 'THB', 'TJS', 'TMT', 'TND', 'TOP', 'TRY', 'TTD', 'TVD', 'TZS',
        'UAH', 'UGX', 'USD', 'UYU', 'UZS', 'VES', 'VND', 'VUV', 'WST', 'XAF', 'XCD', 'XDR', 'XOF', 'XPF', 'YER', 'ZAR', 'ZMW', 'ZWL',
    ];

    /**
     * @return void
     */
    public function __construct(private OptionServiceRepositoryInterface $optionRepository) {}

    /**
     * @return array<string, mixed>
     */
    public function exchangeRate(string $unit = 'TWD', int $timeoutSeconds = 15): array
    {
        $unit = strtoupper($unit);

        if (! in_array($unit, $this->options, true)) {
            throw new RuntimeException('unit not found');
        }

        $exchangeRate = Cache::remember($this->cacheKey($unit), now()->addHour(), function () use ($unit, $timeoutSeconds): array {
            $url = (string) config('services.exchangeRate.domain', '');
            if ($url === '') {
                return [];
            }

            $data = Http::timeout($timeoutSeconds)->get($url.$unit)->json();

            return is_array($data) ? $data : [];
        });

        $rates = (array) data_get($exchangeRate, 'rates', []);

        return [
            'option' => array_keys($rates),
            'rates' => $rates,
            'updated_at' => (string) data_get($exchangeRate, 'date', now()->toDateString()),
        ];
    }

    /**
     * 不可讓使用者久等的地方用：有快取就用快取，沒有才以短逾時查詢；失敗後一分鐘內不再重試。
     *
     * @return array<string, mixed>
     */
    public function quickExchangeRate(string $unit): array
    {
        $unit = strtoupper($unit);
        $failedKey = $this->cacheKey($unit).'_failed';
        if (! Cache::has($this->cacheKey($unit)) && Cache::has($failedKey)) {
            throw new RuntimeException('exchange rate temporarily unavailable');
        }

        try {
            return $this->exchangeRate($unit, 3);
        } catch (Throwable $exception) {
            Cache::put($failedKey, true, now()->addMinute());

            throw $exception;
        }
    }

    private function cacheKey(string $unit): string
    {
        return 'exchangeRate_'.now()->format('Ymd').'_'.$unit;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function categories(): array
    {
        return $this->optionRepository->listCategories();
    }
}
