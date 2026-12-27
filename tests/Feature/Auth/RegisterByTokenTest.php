<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Social\Enums\SocialTypeEnum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * auth/register/token 只接受 thirdParty/checkBind 發出的 token：5 分鐘內有效、限用一次，
 * 其他一律拒絕且不建立帳號。
 */
class RegisterByTokenTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private const LINE = SocialTypeEnum::SOCIAL_TYPE_LINE->value;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.social_login.verify_token' => true,
            'services.line_login.channel_id' => '1234567890',
        ]);
        Http::fake(['api.line.me/*' => Http::response(['sub' => 'U-new', 'aud' => '1234567890'])]);

        $this->createUser(1, 'existing');
    }

    public function test_missing_token_is_rejected_without_creating_user(): void
    {
        $this->postJson('/api/auth/register/token')->assertStatus(422);
        $this->postJson('/api/auth/register/token', ['token' => ''])->assertStatus(422);
        $this->postJson('/api/auth/register/token', ['token' => ['x']])->assertStatus(422);

        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_unknown_token_is_rejected_without_creating_user(): void
    {
        $this->assertTokenRejected('random-garbage');

        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_expired_token_is_rejected_without_creating_user(): void
    {
        $token = $this->issueToken();
        $this->travel(6)->minutes();

        $this->assertTokenRejected($token);

        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_third_party_login_token_is_not_accepted(): void
    {
        Cache::put('auth.thirdParty.'.self::LINE.'.login-token', ['user_id' => 1], now()->addMinutes(5));

        $this->assertTokenRejected('login-token');

        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_valid_token_creates_bound_user_and_later_login_uses_same_user(): void
    {
        $response = $this->postJson('/api/auth/register/token', ['token' => $this->issueToken()])
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.wallet.id', null);

        $userId = (int) $response->json('data.id');
        $user = DB::table('users')->where('id', $userId)->first();
        $this->assertSame(2, DB::table('users')->count());
        $this->assertNotNull($user);
        $this->assertSame(18, strlen((string) $user->account));
        $this->assertSame($userId, (int) DB::table('user_social')->value('user_id'));

        $this->withToken((string) $response->json('data.jwt'))->getJson('/api/wallet')->assertOk();

        $this->checkBind()->assertJsonPath('data.action', 'bind')->assertJsonPath('data.id', $userId);
    }

    public function test_user_profile_comes_from_social(): void
    {
        DB::table('socials')->insert(['id' => 7, 'social_type' => self::LINE, 'social_type_value' => 'U-named']);
        Cache::put('registerByToken_named', ['id' => 7, 'name' => 'New User', 'image' => 'https://example.com/a.png'], now()->addMinutes(5));

        $userId = (int) $this->postJson('/api/auth/register/token', ['token' => 'named'])
            ->assertJsonPath('data.name', 'New User')
            ->json('data.id');

        $this->assertDatabaseHas('users', ['id' => $userId, 'name' => 'New User', 'image' => 'https://example.com/a.png']);
        $this->assertDatabaseHas('user_social', ['user_id' => $userId, 'social_id' => 7]);
    }

    public function test_token_can_only_be_used_once(): void
    {
        $token = $this->issueToken();
        $this->postJson('/api/auth/register/token', ['token' => $token])->assertJsonPath('code', 200);

        $this->assertTokenRejected($token);

        $this->assertSame(2, DB::table('users')->count());
    }

    public function test_second_token_of_same_social_cannot_create_another_user_or_steal_binding(): void
    {
        $first = $this->issueToken();
        $second = $this->issueToken();
        $userId = (int) $this->postJson('/api/auth/register/token', ['token' => $first])->json('data.id');

        $this->assertTokenRejected($second);

        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame($userId, (int) DB::table('user_social')->value('user_id'));
    }

    public function test_token_already_used_for_binding_is_rejected(): void
    {
        $token = $this->issueToken();
        $jwt = $this->userJwt((array) DB::table('users')->where('id', 1)->first());
        $this->withToken($jwt)->postJson('/api/auth/thirdParty/bind', ['token' => $token])->assertJsonPath('code', 200);

        $this->assertTokenRejected($token);

        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(1, (int) DB::table('user_social')->value('user_id'));
    }

    public function test_normal_register_still_works(): void
    {
        $this->postJson('/api/auth/register', ['account' => 'normal', 'password' => '123456', 'name' => 'Normal'])
            ->assertOk()
            ->assertJsonPath('code', 200)
            ->assertJsonPath('data.name', 'Normal');

        $this->assertDatabaseHas('users', ['account' => 'normal', 'name' => 'Normal']);
    }

    private function assertTokenRejected(string $token): void
    {
        $response = $this->postJson('/api/auth/register/token', ['token' => $token]);

        $response->assertJsonPath('status', false)
            ->assertJsonPath('code', 400)
            ->assertJsonPath('message', 'token 過期');
        $this->assertNull($response->json('data.jwt'));
    }

    private function issueToken(): string
    {
        $response = $this->checkBind()->assertJsonPath('data.action', 'not bind');

        return (string) $response->json('data.token');
    }

    private function checkBind(): TestResponse
    {
        return $this->postJson('/api/auth/thirdParty/checkBind', [
            'socialType' => self::LINE,
            'socialTypeValue' => 'U-new',
            'id_token' => 'valid-id-token',
        ]);
    }
}
