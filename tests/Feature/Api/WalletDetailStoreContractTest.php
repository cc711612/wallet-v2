<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Wallet\Entities\WalletDetail;
use App\Domain\Wallet\Repositories\WalletDetailRepositoryInterface;
use App\Domain\Wallet\Support\CurrencyTotal;
use Tests\Concerns\FakesApiAuthentication;
use Tests\TestCase;

class WalletDetailStoreContractTest extends TestCase
{
    use FakesApiAuthentication;

    public function test_it_matches_success_envelope_without_db_access(): void
    {
        $this->fakeApiAuthentication();
        $this->app->bind(WalletDetailRepositoryInterface::class, static fn (): WalletDetailRepositoryInterface => new ApiFakeWalletDetailRepository);

        $payload = [
            'wallet_user_id' => 10,
            'type' => 2,
            'symbol_operation_type_id' => 2,
            'title' => 'Dinner',
            'value' => 300,
            'select_all' => false,
            'users' => [10, 11],
            'splits' => [
                ['user_id' => 10, 'value' => 150],
                ['user_id' => 11, 'value' => 150],
            ],
        ];

        $response = $this->withHeader('Authorization', 'Bearer test')->postJson('/api/wallet/1/detail', $payload);

        $response
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('code', 200)
            ->assertJsonPath('message', '')
            // 自 ef5a406 起 store 成功只回 envelope，不再回傳 wallet_detail
            ->assertJsonPath('data', []);
    }

    /**
     * @return array<string, mixed>
     */
    private function payloadWithNote(string $note): array
    {
        return [
            'wallet_user_id' => 10,
            'type' => 2,
            'symbol_operation_type_id' => 2,
            'title' => 'Dinner',
            'value' => 300,
            'select_all' => false,
            'users' => [10, 11],
            'splits' => [
                ['user_id' => 10, 'value' => 150],
                ['user_id' => 11, 'value' => 150],
            ],
            'note' => $note,
        ];
    }

    public function test_it_accepts_note_at_column_limit(): void
    {
        $this->fakeApiAuthentication();
        $this->app->bind(WalletDetailRepositoryInterface::class, static fn (): WalletDetailRepositoryInterface => new ApiFakeWalletDetailRepository);

        $this->withHeader('Authorization', 'Bearer test')
            ->postJson('/api/wallet/1/detail', $this->payloadWithNote(str_repeat('a', 64)))
            ->assertOk();
    }

    public function test_it_rejects_note_longer_than_column_with_422_not_500(): void
    {
        $this->fakeApiAuthentication();
        $this->app->bind(WalletDetailRepositoryInterface::class, static fn (): WalletDetailRepositoryInterface => new ApiFakeWalletDetailRepository);

        $this->withHeader('Authorization', 'Bearer test')
            ->postJson('/api/wallet/1/detail', $this->payloadWithNote(str_repeat('a', 65)))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['note']);
    }
}

class ApiFakeWalletDetailRepository implements WalletDetailRepositoryInterface
{
    public function publicBalanceAfterExpense(WalletDetail $expense, ?int $excludeDetailId = null): CurrencyTotal
    {
        return new CurrencyTotal(9999.0 - $expense->value());
    }

    /**
     * @param  array<int, int>  $walletUserIds
     */
    public function walletUsersExistInWallet(int $walletId, array $walletUserIds): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(WalletDetail $walletDetail): array
    {
        /** @var array<string, mixed> $attributes */
        $attributes = $walletDetail->toPersistenceAttributes();

        return [
            'id' => 9001,
            'wallet_id' => $attributes['wallet_id'],
            'title' => $attributes['title'],
            'value' => $attributes['value'],
            'type' => $attributes['type'],
            'symbol_operation_type_id' => $attributes['symbol_operation_type_id'],
            'created_at' => now()->toDateTimeString(),
        ];
    }

    public function replaceSplits(int $walletId, int $detailId, array $splits, string $unit): void {}
}
