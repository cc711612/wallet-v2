<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Wallet\Enums\SymbolOperationType;
use App\Domain\Wallet\Enums\WalletDetailType;
use App\Domain\Wallet\Services\WalletDetailService;
use App\Infrastructure\Persistence\Eloquent\Repositories\LineWebhookJobRepository;
use App\Infrastructure\Persistence\Eloquent\Repositories\WalletDetailQueryRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 個人明細只有建立者本人能看、改、刪、結清；帳本管理員也不例外。
 *
 * 帳本 1：alice（成員 10，管理員）、bob（成員 20，一般成員）。
 */
class PersonalDetailVisibilityTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private const PUBLIC_BY_ALICE = 1;

    private const PUBLIC_BY_BOB = 2;

    private const PERSONAL_ALICE = 3;

    private const PERSONAL_BOB = 4;

    /** @var array<int, string> 成員 id => JWT */
    private array $jwt;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        $alice = $this->createUser(1, 'alice');
        $bob = $this->createUser(2, 'bob');
        $this->createWallet(1, 1);
        $this->createWalletUser(10, 1, 1, true);
        $this->createWalletUser(20, 1, 2);
        $this->jwt = [10 => $this->userJwt($alice), 20 => $this->userJwt($bob)];

        $this->createDetail(self::PUBLIC_BY_ALICE, 10, false, 100);
        $this->createDetail(self::PUBLIC_BY_BOB, 20, false, 200);
        $this->createDetail(self::PERSONAL_ALICE, 10, true, 3000);
        $this->createDetail(self::PERSONAL_BOB, 20, true, 4000);
    }

    /**
     * @return array<string, array{0:int, 1:int, 2:int}> 檢視者、自己的個人明細、別人的個人明細
     */
    public static function viewers(): array
    {
        return [
            'admin' => [10, self::PERSONAL_ALICE, self::PERSONAL_BOB],
            'member' => [20, self::PERSONAL_BOB, self::PERSONAL_ALICE],
        ];
    }

    #[DataProvider('viewers')]
    public function test_list_hides_personal_details_of_others(int $viewer, int $own, int $others): void
    {
        $expected = [self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB, $own];

        $this->assertSame($expected, $this->listIds($viewer, 'GET'));
        $this->assertSame($expected, $this->listIds($viewer, 'POST'));
    }

    #[DataProvider('viewers')]
    public function test_list_is_personal_filter_keeps_current_result(int $viewer, int $own, int $others): void
    {
        foreach (['GET', 'POST'] as $method) {
            $this->assertSame([$own], $this->listIds($viewer, $method, ['is_personal' => 1]));
            $this->assertSame([self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB], $this->listIds($viewer, $method, ['is_personal' => 0]));
        }
    }

    public function test_guest_member_token_only_sees_public_and_own(): void
    {
        $this->createWalletUser(30, 1, null, false, 'guest-token');

        $ids = $this->getJson('/api/wallet/1/detail?member_token=guest-token')->assertOk()->json('data.wallet.details.*.id');
        sort($ids);

        $this->assertSame([self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB], $ids);
    }

    public function test_no_personal_detail_without_member_identity(): void
    {
        $repository = new WalletDetailQueryRepository;

        foreach ([null, 0] as $unknownMember) {
            $this->assertSame([], $repository->listDetails(1, true, $unknownMember));
            $this->assertEqualsCanonicalizing(
                [self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB],
                array_column($repository->listDetails(1, null, $unknownMember), 'id')
            );
        }

        $this->expectException(RuntimeException::class);
        app(WalletDetailService::class)->show(1, self::PERSONAL_BOB, 0);
    }

    #[DataProvider('viewers')]
    public function test_show_rejects_personal_detail_of_others(int $viewer, int $own, int $others): void
    {
        foreach (['GET', 'POST'] as $method) {
            $this->as($viewer, $method, '/api/wallet/1/detail/'.$others)
                ->assertJsonPath('code', 400)
                ->assertJsonPath('message', '參數有誤')
                ->assertJsonMissingPath('data.wallet');
            $this->as($viewer, $method, '/api/wallet/1/detail/'.$own)
                ->assertJsonPath('code', 200)
                ->assertJsonPath('data.wallet.wallet_detail.id', $own);
            $this->as($viewer, $method, '/api/wallet/1/detail/'.self::PUBLIC_BY_BOB)
                ->assertJsonPath('data.wallet.wallet_detail.id', self::PUBLIC_BY_BOB);
        }
    }

    #[DataProvider('viewers')]
    public function test_update_rejects_personal_detail_of_others(int $viewer, int $own, int $others): void
    {
        $before = DB::table('wallet_details')->where('id', $others)->first();

        // 帶 is_personal=false 也不能把別人的個人明細改成公開
        foreach ([true, false] as $isPersonal) {
            foreach (['PUT', 'PATCH'] as $method) {
                $this->as($viewer, $method, '/api/wallet/1/detail/'.$others, $this->payload($viewer, $isPersonal))
                    ->assertJsonPath('code', 400)
                    ->assertJsonPath('message', '參數有誤');
            }
        }
        $this->assertEquals($before, DB::table('wallet_details')->where('id', $others)->first());

        foreach ([[$own, true], [self::PUBLIC_BY_ALICE, false], [self::PUBLIC_BY_BOB, false]] as [$id, $isPersonal]) {
            $this->as($viewer, 'PUT', '/api/wallet/1/detail/'.$id, $this->payload($viewer, $isPersonal))->assertJsonPath('code', 200);
            $this->assertSame('changed', DB::table('wallet_details')->where('id', $id)->value('title'));
        }
    }

    #[DataProvider('viewers')]
    public function test_destroy_rejects_personal_detail_of_others(int $viewer, int $own, int $others): void
    {
        $this->as($viewer, 'DELETE', '/api/wallet/1/detail/'.$others)
            ->assertJsonPath('code', 400)
            ->assertJsonPath('message', '參數有誤');
        $this->assertNotSoftDeleted('wallet_details', ['id' => $others]);

        $this->as($viewer, 'DELETE', '/api/wallet/1/detail/'.$own)->assertJsonPath('code', 200);
        $this->assertSoftDeleted('wallet_details', ['id' => $own]);
    }

    public function test_admin_can_still_delete_public_detail_of_others(): void
    {
        $this->as(10, 'DELETE', '/api/wallet/1/detail/'.self::PUBLIC_BY_BOB)->assertJsonPath('code', 200);

        $this->assertSoftDeleted('wallet_details', ['id' => self::PUBLIC_BY_BOB]);
    }

    #[DataProvider('viewers')]
    public function test_checkout_and_undo_skip_personal_detail_of_others(int $viewer, int $own, int $others): void
    {
        $all = [self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB, self::PERSONAL_ALICE, self::PERSONAL_BOB];

        $this->as($viewer, 'PUT', '/api/wallet/1/detail/checkout', ['checkout_id' => $all])->assertJsonPath('code', 200);
        $this->assertSame([$others], $this->idsWhereCheckoutIsNull());

        DB::table('wallet_details')->update(['checkout_at' => '2026-12-01 10:00:00']);
        $this->as($viewer, 'PUT', '/api/wallet/1/detail/undo_checkout', ['checkout_at' => '2026-12-01'])->assertJsonPath('code', 200);
        $this->assertSame([self::PUBLIC_BY_ALICE, self::PUBLIC_BY_BOB, $own], $this->idsWhereCheckoutIsNull());
    }

    public function test_line_summary_does_not_show_content_of_personal_detail(): void
    {
        $summary = (array) app(LineWebhookJobRepository::class)->getWalletCalculateSummary(1);

        $this->assertSame('detail-'.self::PUBLIC_BY_BOB, data_get($summary, 'analysis.max_expense.title'));
        $this->assertEquals(200, data_get($summary, 'analysis.max_expense.value'));
        // 金額統計維持原本算法（含個人明細）
        $this->assertEquals(7300, $summary['total']);
        $this->assertSame(4, data_get($summary, 'analysis.expense_count'));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function as(int $viewer, string $method, string $uri, array $data = []): TestResponse
    {
        return $this->withToken($this->jwt[$viewer])->json($method, $uri, $data);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, int>
     */
    private function listIds(int $viewer, string $method, array $query = []): array
    {
        $response = $method === 'GET'
            ? $this->as($viewer, 'GET', '/api/wallet/1/detail?'.http_build_query($query))
            : $this->as($viewer, 'POST', '/api/wallet/1/detail/list', $query);

        $ids = $response->assertOk()->json('data.wallet.details.*.id');
        sort($ids);

        return $ids;
    }

    /**
     * @return array<int, int>
     */
    private function idsWhereCheckoutIsNull(): array
    {
        return DB::table('wallet_details')->whereNull('checkout_at')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function createDetail(int $id, int $createdBy, bool $isPersonal, int $value): void
    {
        DB::table('wallet_details')->insert([
            'id' => $id,
            'wallet_id' => 1,
            'type' => WalletDetailType::GENERAL_EXPENSE->value,
            'symbol_operation_type_id' => SymbolOperationType::DECREMENT->value,
            'title' => 'detail-'.$id,
            'value' => $value,
            'unit' => 'TWD',
            'select_all' => 0,
            'splits' => '[]',
            'is_personal' => $isPersonal ? 1 : 0,
            'payment_wallet_user_id' => $createdBy,
            'date' => '2026-12-01',
            'created_by' => $createdBy,
            'updated_by' => $createdBy,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $viewer, bool $isPersonal): array
    {
        return [
            'type' => WalletDetailType::GENERAL_EXPENSE->value,
            'symbol_operation_type_id' => SymbolOperationType::DECREMENT->value,
            'title' => 'changed',
            'value' => 1,
            'select_all' => false,
            'is_personal' => $isPersonal,
            'payment_wallet_user_id' => $viewer,
            'users' => [$viewer],
        ];
    }
}
