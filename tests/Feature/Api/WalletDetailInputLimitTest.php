<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 新增與修改明細的備註長度、金額上限：超過要回 422 與中文訊息，且不寫入資料。
 */
class WalletDetailInputLimitTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private const MAX_VALUE = 999_999_999_999;

    private string $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $user = $this->createUser(1, 'user');
        $this->createWallet(1, 1);
        $this->createWalletUser(10, 1, 1, true);
        $this->createWalletUser(11, 1, null);
        $this->jwt = $this->userJwt($user);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function acceptedProvider(): array
    {
        return [
            '備註 64 個中文字' => [['note' => str_repeat('字', 64)]],
            '沒有備註' => [['note' => null]],
            '金額為 0' => [['value' => 0]],
            '金額 4 位小數' => [['value' => 0.0001]],
            '金額為數字字串' => [['value' => '1234.56']],
            '金額剛好在上限' => [['value' => self::MAX_VALUE]],
            '外幣大額' => [['value' => 1_500_000_000, 'unit' => 'VND', 'rates' => 786.94]],
            '外幣小數' => [['value' => 12.345, 'unit' => 'KWD', 'rates' => 0.0094]],
            '公費收入剛好在上限' => [[
                'value' => self::MAX_VALUE,
                'type' => WalletDetailType::PUBLIC_EXPENSE->value,
                'symbol_operation_type_id' => SymbolOperationType::INCREMENT->value,
                'payment_wallet_user_id' => null,
            ]],
            '分攤小數' => [['value' => 100, 'splits' => [['user_id' => 10, 'value' => 33.3333], ['user_id' => 11, 'value' => 66.6667]]]],
            '分攤剛好在上限' => [['value' => self::MAX_VALUE, 'splits' => [['user_id' => 10, 'value' => self::MAX_VALUE]]]],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function rejectedProvider(): array
    {
        $valueMessage = '金額最多 999999999999（12 位數）';
        $splitMessage = '分攤金額最多 999999999999（12 位數）';

        return [
            '備註 65 個中文字' => [['note' => str_repeat('字', 65)], 'note', '備註最多 64 字'],
            '金額超過上限 1' => [['value' => self::MAX_VALUE + 1], 'value', $valueMessage],
            '金額超過上限不到 1' => [['value' => 999_999_999_999.5], 'value', $valueMessage],
            '金額字串超過上限' => [['value' => '1000000000000'], 'value', $valueMessage],
            '金額超過欄位範圍' => [['value' => 1e15], 'value', $valueMessage],
            '第二筆分攤超過上限' => [
                ['splits' => [['user_id' => 10, 'value' => 100], ['user_id' => 11, 'value' => self::MAX_VALUE + 1]]],
                'splits.1.value',
                $splitMessage,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('acceptedProvider')]
    public function test_store_accepts_input_within_limits(array $input): void
    {
        $this->store($input)->assertOk()->assertJsonPath('code', 200);

        $this->assertDatabaseCount('wallet_details', 1);
        $this->assertStored($input, (int) DB::table('wallet_details')->value('id'));
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('acceptedProvider')]
    public function test_update_accepts_input_within_limits(array $input): void
    {
        $id = $this->existingDetailId();

        $this->update($id, $input)->assertOk()->assertJsonPath('code', 200);

        $this->assertStored($input, $id);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('rejectedProvider')]
    public function test_store_rejects_input_over_limits(array $input, string $field, string $message): void
    {
        $this->assertRejected($this->store($input), $field, $message);

        $this->assertDatabaseCount('wallet_details', 0);
        $this->assertDatabaseCount('wallet_detail_splits', 0);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('rejectedProvider')]
    public function test_update_rejects_input_over_limits(array $input, string $field, string $message): void
    {
        $id = $this->existingDetailId();
        $before = $this->snapshot();

        $this->assertRejected($this->update($id, $input), $field, $message);

        $this->assertEquals($before, $this->snapshot());
    }

    private function assertRejected(TestResponse $response, string $field, string $message): void
    {
        $response
            ->assertStatus(422)
            ->assertJsonPath('message', $message)
            ->assertExactJson(['message' => $message, 'errors' => [$field => [$message]]]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function assertStored(array $input, int $id): void
    {
        $expected = [...$this->payload(), ...$input];
        $detail = DB::table('wallet_details')->find($id);

        $this->assertSame($expected['note'], $detail->note);
        $this->assertSame((float) $expected['value'], (float) $detail->value);
        $this->assertEquals(
            array_column($expected['splits'], 'value', 'user_id'),
            DB::table('wallet_detail_splits')->where('wallet_detail_id', $id)->whereNull('deleted_at')->pluck('value', 'wallet_user_id')->all()
        );
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function snapshot(): array
    {
        return [
            'details' => DB::table('wallet_details')->get()->all(),
            'splits' => DB::table('wallet_detail_splits')->get()->all(),
        ];
    }

    private function existingDetailId(): int
    {
        $this->store(['splits' => [['user_id' => 10, 'value' => 200], ['user_id' => 11, 'value' => 100]]])
            ->assertOk()
            ->assertJsonPath('code', 200);

        return (int) DB::table('wallet_details')->value('id');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function store(array $input): TestResponse
    {
        return $this->withToken($this->jwt)->postJson('/api/wallet/1/detail', [...$this->payload(), ...$input]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function update(int $id, array $input): TestResponse
    {
        return $this->withToken($this->jwt)->putJson('/api/wallet/1/detail/'.$id, [...$this->payload(), ...$input]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return [
            'type' => WalletDetailType::GENERAL_EXPENSE->value,
            'symbol_operation_type_id' => SymbolOperationType::DECREMENT->value,
            'payment_wallet_user_id' => 10,
            'title' => '測試項目',
            'value' => 300,
            'unit' => 'TWD',
            'select_all' => true,
            'date' => '2020-01-01',
            'note' => '測試備註',
            'splits' => [],
        ];
    }
}
