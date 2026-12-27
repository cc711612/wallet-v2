<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Support\JwtTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 已綁定會員的帳本成員，不能再用「帳本代碼＋成員名稱」登入；其他登入方式不受影響。
 */
class GuestLoginBoundMemberTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private const REJECTED_MESSAGE = '此成員已綁定會員，請改用會員登入';

    /** @var array<string, mixed> */
    private array $carol;

    /** @var array<string, mixed> */
    private array $guest;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createUser(1, 'alice');
        $this->createUser(2, 'bob');
        $this->carol = $this->createUser(3, 'carol');
        $this->createWallet(1, 1);
        $this->createWalletUser(10, 1, 1, true);
        $this->createWalletUser(11, 1, 3);
        $this->guest = $this->createWalletUser(12, 1, null);
    }

    public function test_bound_member_cannot_login_by_name_and_token_is_not_rotated(): void
    {
        $response = $this->loginByName('member-11');

        $this->assertRejected($response);
        $this->assertSame('member-token-11', $this->memberToken(11));
    }

    public function test_unbound_member_can_still_login_by_name(): void
    {
        $response = $this->loginByName('member-12')
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.id', 12);

        $this->assertSame($this->memberToken(12), $response->json('data.member_token'));
        $this->assertNotSame('member-token-12', $this->memberToken(12));

        $this->withToken((string) $response->json('data.jwt'))
            ->postJson('/api/wallet/1/detail/list')
            ->assertOk();
    }

    public function test_admin_keeps_existing_rejection(): void
    {
        $this->loginByName('member-10')
            ->assertOk()
            ->assertJsonPath('code', 401)
            ->assertJsonPath('message', '管理者不得使用此方式登入');
    }

    public function test_new_member_can_join_then_login_by_name(): void
    {
        $this->postJson('/api/wallet/auth/register', ['code' => 'W0000001', 'name' => 'newcomer'])
            ->assertOk()
            ->assertJsonPath('code', 200);

        $this->loginByName('newcomer')->assertOk()->assertJsonPath('code', 200);
    }

    public function test_bound_member_gets_own_identity_by_user_login(): void
    {
        $response = $this->postJson('/api/auth/login', ['account' => 'carol', 'password' => 'secret'])
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.walletUsers.0.id', 11);

        $this->withToken((string) $response->json('data.jwt'))
            ->postJson('/api/wallet/1/detail/list')
            ->assertOk();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function bindingFlows(): array
    {
        return [
            '會員登入時綁定' => ['login'],
            '以帳本代碼與名稱綁定' => ['wallet'],
        ];
    }

    #[DataProvider('bindingFlows')]
    public function test_guest_can_bind_and_is_rejected_by_name_afterwards(string $flow): void
    {
        $guestJwt = (string) $this->loginByName('member-12')->assertJsonPath('code', 200)->json('data.jwt');
        $tokenBeforeBind = $this->memberToken(12);

        if ($flow === 'login') {
            $this->withToken($guestJwt)
                ->postJson('/api/auth/login', ['account' => 'bob', 'password' => 'secret', 'type' => 'bind'])
                ->assertOk()
                ->assertJsonPath('code', 200);
        } else {
            $bob = (array) DB::table('users')->where('id', 2)->first();
            $this->withToken($this->userJwt($bob))
                ->postJson('/api/wallet/bind', ['code' => 'W0000001', 'name' => 'member-12'])
                ->assertOk()
                ->assertJsonPath('code', 200);
        }

        $this->assertSame(2, (int) DB::table('wallet_users')->where('id', 12)->value('user_id'));
        $this->assertRejected($this->loginByName('member-12'));
        $this->assertSame($tokenBeforeBind, $this->memberToken(12));

        // 綁定前就登入的裝置不必重新登入
        $this->withToken($guestJwt)->postJson('/api/wallet/1/detail/list')->assertOk();
    }

    public function test_existing_credentials_of_bound_member_keep_working_after_rejection(): void
    {
        $guestJwt = app(JwtTokenService::class)->makeWalletUserJwt(['id' => 11, 'name' => 'member-11']);

        $this->assertRejected($this->loginByName('member-11'));

        $this->withToken($guestJwt)->postJson('/api/wallet/1/detail/list')->assertOk();
        $this->withToken($this->userJwt($this->carol))->postJson('/api/wallet/1/detail/list')->assertOk();

        $this->flushHeaders();
        $this->postJson('/api/wallet/1/detail/list', ['member_token' => 'member-token-11'])->assertOk();
        $this->postJson('/api/wallet/auth/login/token', ['code' => 'W0000001', 'member_token' => 'member-token-11'])
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.id', 11);
    }

    public function test_bound_member_cannot_be_rebound_or_reregistered_by_name(): void
    {
        $bob = (array) DB::table('users')->where('id', 2)->first();

        $this->withToken($this->userJwt($bob))
            ->postJson('/api/wallet/bind', ['code' => 'W0000001', 'name' => 'member-11'])
            ->assertJsonPath('status', false);
        $this->flushHeaders();
        $this->postJson('/api/wallet/auth/register', ['code' => 'W0000001', 'name' => 'member-11'])
            ->assertJsonMissingPath('data.member_token');

        $this->assertSame(3, (int) DB::table('wallet_users')->where('id', 11)->value('user_id'));
        $this->assertSame('member-token-11', $this->memberToken(11));
        $this->assertSame(1, DB::table('wallet_users')->where('wallet_id', 1)->where('name', 'member-11')->count());
    }

    public function test_member_list_does_not_expose_tokens(): void
    {
        $response = $this->postJson('/api/wallet/user', ['code' => 'W0000001'])
            ->assertOk()
            ->assertJsonCount(3, 'data.wallet.users');

        $this->assertStringNotContainsString('token', (string) $response->getContent());
        $this->assertStringNotContainsString((string) $this->guest['token'], (string) $response->getContent());
    }

    private function loginByName(string $name): TestResponse
    {
        $this->flushHeaders();

        return $this->postJson('/api/wallet/auth/login', ['code' => 'W0000001', 'name' => $name]);
    }

    private function assertRejected(TestResponse $response): void
    {
        $response->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('code', 400)
            ->assertJsonPath('message', self::REJECTED_MESSAGE)
            ->assertJsonMissingPath('data.member_token')
            ->assertJsonMissingPath('data.jwt');
    }

    private function memberToken(int $walletUserId): string
    {
        return (string) DB::table('wallet_users')->where('id', $walletUserId)->value('token');
    }
}
