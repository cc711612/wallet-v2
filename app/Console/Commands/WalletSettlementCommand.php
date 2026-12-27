<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Wallet\Entities\WalletEntity;
use App\Domain\Wallet\Services\WalletService;
use Illuminate\Console\Command;

class WalletSettlementCommand extends Command
{
    protected $signature = 'wallet:settlement {wallet_id : Wallet ID}';

    protected $description = 'Calculate wallet settlement summary';

    public function __construct(private WalletService $walletService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $walletId = (int) $this->argument('wallet_id');
        $wallet = WalletEntity::query()->find($walletId);
        if ($wallet === null) {
            $this->error("Wallet {$walletId} not found.");

            return self::FAILURE;
        }

        $result = $this->walletService->calculation($walletId);
        $walletData = (array) data_get($result, 'wallet', []);

        $this->info('Wallet settlement summary');
        $rows = [
            ['wallet_id', (string) $walletId],
            ['title', (string) $wallet->title],
            ['income', (string) data_get($walletData, 'total.income', 0)],
            ['expenses', (string) data_get($walletData, 'total.expenses', 0)],
            ['public_income', (string) data_get($walletData, 'total.public.income', 0)],
            ['public_expenses', (string) data_get($walletData, 'total.public.expenses', 0)],
        ];
        foreach ((array) data_get($walletData, 'total.unconverted', []) as $unit => $amounts) {
            $rows[] = ["unconverted {$unit} (income / expenses)", $amounts['income'].' / '.$amounts['expenses']];
        }
        if (data_get($walletData, 'total.personal_unconverted', false)) {
            $rows[] = ['personal_unconverted', '部分個人明細查不到匯率，未計入'];
        }
        $this->table(['field', 'value'], $rows);

        return self::SUCCESS;
    }
}
