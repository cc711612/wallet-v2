<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Social\Enums\SocialTypeEnum;
use App\Support\JwtTokenService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Telescope\Telescope;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsAuthFixtures;
use Tests\TestCase;

/**
 * 第三方登入 id_token 驗證的三種模式：off、observe（只記錄）、enforce（強制）。
 */
class SocialLoginVerificationTest extends TestCase
{
    use BuildsAuthFixtures;
    use RefreshDatabase;

    private const LINE = SocialTypeEnum::SOCIAL_TYPE_LINE->value;

    private const CHANNEL_ID = '1234567890';

    private const ID_TOKEN = 'header.sample-id-token.signature';

    private const REJECTED = '第三方登入驗證失敗';

    private string $logDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDirectory = sys_get_temp_dir().'/social-verification-'.Str::random(12);
        File::ensureDirectoryExists($this->logDirectory);
        config([
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->logDirectory.'/laravel.log',
            'logging.channels.social_verification.path' => $this->logDirectory.'/social-verification.log',
            'services.social_login.verify_token' => false,
            'services.social_login.verify_mode' => null,
            'services.line_login.channel_id' => self::CHANNEL_ID,
        ]);
        Log::forgetChannel('single');
        Log::forgetChannel('social_verification');

        $this->createUser(1, 'bound');
        DB::table('socials')->insert(['id' => 1, 'social_type' => self::LINE, 'social_type_value' => 'U-bound']);
        DB::table('user_social')->insert(['user_id' => 1, 'social_id' => 1]);
    }

    protected function tearDown(): void
    {
        Str::createRandomStringsNormally();
        File::deleteDirectory($this->logDirectory);

        parent::tearDown();
    }

    /**
     * @return array<string, array{string, array<string, string>, Closure|null, string}>
     */
    public static function outcomes(): array
    {
        $token = ['id_token' => self::ID_TOKEN];
        $error = static fn (string $description, int $status = 400): Closure => static fn () => Http::response(['error' => 'invalid_request', 'error_description' => $description], $status);

        return [
            '通過' => ['verified', $token, static fn () => Http::response(self::claims()), self::CHANNEL_ID],
            '沒送' => ['missing', [], null, self::CHANNEL_ID],
            '不符' => ['mismatch', $token, static fn () => Http::response(self::claims(['sub' => 'U-other'])), self::CHANNEL_ID],
            '過期' => ['expired', $token, $error('IdToken expired.'), self::CHANNEL_ID],
            'channel 不符（LINE 回報）' => ['channel_mismatch', $token, $error('Invalid IdToken Audience.'), self::CHANNEL_ID],
            'channel 不符（回應的 aud）' => ['channel_mismatch', $token, static fn () => Http::response(self::claims(['aud' => 'other'])), self::CHANNEL_ID],
            '憑證無效' => ['invalid', $token, $error('Invalid IdToken.'), self::CHANNEL_ID],
            '回應缺少 sub' => ['invalid', $token, static fn () => Http::response('ok'), self::CHANNEL_ID],
            '連不上或逾時' => ['unreachable', $token, static fn () => throw new ConnectionException('cURL error 28: timed out'), self::CHANNEL_ID],
            'LINE 服務異常' => ['unreachable', $token, static fn () => Http::response('', 503), self::CHANNEL_ID],
            'LINE 限流' => ['unreachable', $token, static fn () => Http::response('', 429), self::CHANNEL_ID],
            '未設定，有送' => ['not_configured', $token, null, ''],
            '未設定，沒送' => ['not_configured', [], null, ''],
        ];
    }

    /**
     * @param  array<string, string>  $extra
     */
    #[DataProvider('outcomes')]
    public function test_observe_records_result_and_responds_exactly_like_off(string $expected, array $extra, ?Closure $provider, string $channelId): void
    {
        $this->freezeSecond();
        config(['services.line_login.channel_id' => $channelId]);
        $calls = 0;
        $this->fakeProvider($provider, $calls);

        foreach (['U-bound' => 'bind', 'U-new' => 'not bind'] as $socialId => $action) {
            $off = $this->withMode('off')->checkBind($socialId, $extra);
            $this->assertSame([], $this->records());
            $this->assertSame(0, $calls);

            $observe = $this->withMode('observe')->checkBind($socialId, $extra);

            $off->assertOk()->assertJsonPath('data.action', $action);
            $this->assertSame($off->getStatusCode(), $observe->getStatusCode());
            $this->assertSame($this->comparableBody($off), $this->comparableBody($observe));

            $records = $this->records();
            $this->assertCount(1, $records);
            $this->assertSame(['mode', 'provider', 'result', 'duration_ms'], array_keys($records[0]));
            $this->assertSame('observe', $records[0]['mode']);
            $this->assertSame('line', $records[0]['provider']);
            // provider 的假回應固定為 U-bound，換成另一個 id 時通過會變成不符
            $this->assertSame($socialId === 'U-new' && $expected === 'verified' ? 'mismatch' : $expected, $records[0]['result']);
            $this->assertSame($provider === null ? 0 : 1, $calls);

            $calls = 0;
            $this->clearLogs();
        }
    }

    /**
     * @param  array<string, string>  $extra
     */
    #[DataProvider('outcomes')]
    public function test_enforce_only_accepts_verified(string $expected, array $extra, ?Closure $provider, string $channelId): void
    {
        config(['services.line_login.channel_id' => $channelId]);
        $calls = 0;
        $this->fakeProvider($provider, $calls);

        $response = $this->withMode('enforce')->checkBind('U-bound', $extra)->assertOk();

        if ($expected === 'verified') {
            $response->assertJsonPath('code', 200)->assertJsonPath('data.action', 'bind')->assertJsonPath('data.id', 1);
        } else {
            $response->assertJsonPath('status', false)->assertJsonPath('code', 400)->assertJsonPath('message', self::REJECTED);
            $this->assertNull($response->json('data.jwt'));
        }
        $this->assertSame([$expected], array_column($this->records(), 'result'));
        $this->assertSame(['enforce'], array_column($this->records(), 'mode'));
    }

    public function test_logs_do_not_contain_credentials_or_personal_data(): void
    {
        $sensitive = [self::ID_TOKEN, 'U-bound', 'U-other', 'person@example.com', 'Sample Person', 'sample-picture'];
        foreach (['observe', 'enforce'] as $mode) {
            foreach (self::outcomes() as [, $extra, $provider, $channelId]) {
                config(['services.line_login.channel_id' => $channelId]);
                $calls = 0;
                $this->fakeProvider($provider, $calls);
                $this->withMode($mode)->checkBind('U-bound', $extra);
                $this->travel(2)->minutes();
            }
        }

        $this->assertCount(2 * count(self::outcomes()), $this->records());
        $contents = implode("\n", array_map(static fn ($file): string => $file->getContents(), File::files($this->logDirectory)));
        $this->assertStringContainsString('SocialTokenVerifier', $contents);
        foreach ($sensitive as $value) {
            $this->assertStringNotContainsString($value, $contents);
        }
    }

    public function test_telescope_does_not_store_id_token_or_provider_exchange(): void
    {
        $this->assertContains('id_token', Telescope::$hiddenRequestParameters);

        $recordingDuringRequest = null;
        Http::fake(function () use (&$recordingDuringRequest) {
            $recordingDuringRequest = Telescope::$shouldRecord;

            return Http::response(self::claims());
        });
        $original = Telescope::$shouldRecord;
        Telescope::$shouldRecord = true;
        try {
            $this->withMode('observe')->checkBind('U-bound', ['id_token' => self::ID_TOKEN]);
            $this->assertFalse($recordingDuringRequest);
            $this->assertTrue(Telescope::$shouldRecord);
        } finally {
            Telescope::$shouldRecord = $original;
        }
    }

    public function test_provider_request_uses_short_total_timeout(): void
    {
        $timeouts = [];
        Http::fake(function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = [$options['connect_timeout'], $options['timeout']];

            return Http::response(self::claims());
        });

        $this->withMode('observe')->checkBind('U-bound', ['id_token' => self::ID_TOKEN]);
        $this->withMode('enforce')->checkBind('U-bound', ['id_token' => self::ID_TOKEN]);

        $this->assertSame([[2.0, 2.0], [5.0, 5.0]], $timeouts);
    }

    public function test_unset_mode_keeps_previous_switch_behaviour(): void
    {
        Http::fake();

        config(['services.social_login.verify_token' => false]);
        $this->withMode(null)->checkBind('U-bound')->assertJsonPath('data.action', 'bind');
        $this->assertSame([], $this->records());

        config(['services.social_login.verify_token' => true]);
        $this->withMode(null)->checkBind('U-bound')->assertJsonPath('code', 400)->assertJsonPath('message', self::REJECTED);

        Http::assertNothingSent();
    }

    public function test_unrecognized_mode_does_not_interrupt_login_and_is_reported(): void
    {
        Http::fake(['api.line.me/*' => Http::response(self::claims())]);

        $this->withMode('obsreve')->checkBind('U-bound')->assertJsonPath('data.action', 'bind');

        $this->assertSame(['observe'], array_column($this->records(), 'mode'));
        $this->artisan('social:verification-stats')->expectsOutputToContain('無法辨識')->assertSuccessful();
    }

    public function test_login_succeeds_when_record_cannot_be_written(): void
    {
        File::put($this->logDirectory.'/not-a-directory', '');
        config(['logging.channels.social_verification.path' => $this->logDirectory.'/not-a-directory/social-verification.log']);
        Log::forgetChannel('social_verification');
        Http::fake(['api.line.me/*' => Http::response(self::claims())]);
        $previous = ini_set('error_log', $this->logDirectory.'/php-error.log');

        try {
            $this->withMode('observe')->checkBind('U-bound', ['id_token' => self::ID_TOKEN])->assertJsonPath('data.action', 'bind');
        } finally {
            ini_set('error_log', (string) $previous);
        }
        $this->assertStringContainsString('SocialVerificationRecorder', File::get($this->logDirectory.'/php-error.log'));
    }

    /**
     * @param  array<string, string>  $extra
     */
    #[DataProvider('outcomes')]
    public function test_login_result_is_unchanged_when_no_log_can_be_written(string $expected, array $extra, ?Closure $provider, string $channelId): void
    {
        $this->freezeSecond();
        config(['services.line_login.channel_id' => $channelId]);
        File::put($this->logDirectory.'/not-a-directory', '');
        foreach (['single' => 'laravel', 'social_verification' => 'social-verification'] as $channel => $file) {
            config(["logging.channels.{$channel}.path" => $this->logDirectory."/not-a-directory/{$file}.log"]);
            Log::forgetChannel($channel);
        }
        $calls = 0;
        $this->fakeProvider($provider, $calls);
        $previous = ini_set('error_log', $this->logDirectory.'/php-error.log');

        try {
            foreach (['U-bound' => 'bind', 'U-new' => 'not bind'] as $socialId => $action) {
                $off = $this->withMode('off')->checkBind($socialId, $extra)->assertOk()->assertJsonPath('data.action', $action);
                $observe = $this->withMode('observe')->checkBind($socialId, $extra);

                $this->assertSame($off->getStatusCode(), $observe->getStatusCode());
                $this->assertSame($this->comparableBody($off), $this->comparableBody($observe));
            }

            $this->withMode('enforce')->checkBind('U-bound', $extra)
                ->assertOk()
                ->assertJsonPath('code', $expected === 'verified' ? 200 : 400)
                ->assertJsonPath('message', $expected === 'verified' ? '' : self::REJECTED);
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function test_enforced_new_account_uses_verified_id(): void
    {
        Http::fake(['api.line.me/*' => Http::response(self::claims(['sub' => 'U-new']))]);

        $this->withMode('enforce')->checkBind('U-new', ['id_token' => self::ID_TOKEN])->assertJsonPath('data.action', 'not bind');

        $this->assertDatabaseHas('socials', ['social_type' => self::LINE, 'social_type_value' => 'U-new']);
    }

    public function test_stats_command_counts_each_result_per_day(): void
    {
        $this->travelTo('2026-03-10 12:00:00');
        $line = static fn (string $date, string $result, int $ms, string $provider = 'line'): string => sprintf(
            '[%s 10:00:00] testing.INFO: social_login.verification {"mode":"observe","provider":"%s","result":"%s","duration_ms":%d}', $date, $provider, $result, $ms);
        File::put($this->logDirectory.'/social-verification-2026-03-01.log', $line('2026-03-01', 'verified', 900));
        File::put($this->logDirectory.'/social-verification-2026-03-09.log', implode("\n", [
            $line('2026-03-09', 'missing', 0), $line('2026-03-09', 'missing', 1), $line('2026-03-09', 'verified', 80), 'broken line',
        ]));
        File::put($this->logDirectory.'/social-verification-2026-03-10.log', implode("\n", [
            $line('2026-03-10', 'expired', 120), $line('2026-03-10', 'verified', 50, 'google'),
        ]));

        config(['services.social_login.verify_mode' => 'observe']);
        $this->assertSame(0, Artisan::call('social:verification-stats', ['--days' => 2]));
        $output = Artisan::output();

        $this->assertStringContainsString('目前模式：observe', $output);
        $this->assertStringContainsString('LINE_LOGIN_CHANNEL_ID：已設定', $output);
        $this->assertStringNotContainsString(self::CHANNEL_ID, $output);
        $rows = [];
        foreach (explode("\n", $output) as $row) {
            $cells = array_map('trim', explode('|', trim($row, '| ')));
            if (count($cells) > 1) {
                $rows[$cells[0]] = $cells;
            }
        }
        $byName = static fn (string $key): array => array_combine($rows['date'], $rows[$key]);
        $this->assertArrayNotHasKey('2026-03-01', $rows);
        $this->assertSame(['2', '1', '0', '80'], [$byName('2026-03-09')['missing'], $byName('2026-03-09')['verified'], $byName('2026-03-09')['expired'], $byName('2026-03-09')['max_ms']]);
        $this->assertSame(['2', '1', '1', '120'], [$byName('total')['missing'], $byName('total')['verified'], $byName('total')['expired'], $byName('total')['max_ms']]);
    }

    public function test_stats_command_reads_records_written_by_login(): void
    {
        $this->withMode('observe')->checkBind('U-bound');

        $this->assertSame(0, Artisan::call('social:verification-stats', ['--days' => 1]));
        $this->assertMatchesRegularExpression('/\| total +\| 0 +\| 1 +\|/', Artisan::output());
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private static function claims(array $overrides = []): array
    {
        return [
            'sub' => 'U-bound',
            'aud' => self::CHANNEL_ID,
            'name' => 'Sample Person',
            'email' => 'person@example.com',
            'picture' => 'https://example.com/sample-picture',
            ...$overrides,
        ];
    }

    private function fakeProvider(?Closure $provider, int &$calls): void
    {
        Http::clearResolvedInstances();
        $this->app->forgetInstance(Factory::class);
        Http::preventStrayRequests();
        Http::fake(function () use ($provider, &$calls) {
            $calls++;
            $this->assertNotNull($provider, '這個情況不應向 provider 發出請求');

            return $provider();
        });
    }

    private function withMode(?string $mode): self
    {
        config(['services.social_login.verify_mode' => $mode]);

        return $this;
    }

    /**
     * 使用目前前端送出的欄位；每次呼叫都重設隨機字串，讓回應可逐字比較。
     *
     * @param  array<string, string>  $extra
     */
    private function checkBind(string $socialId, array $extra = []): TestResponse
    {
        Str::createRandomStringsUsing(static fn (int $length): string => str_repeat('r', $length));

        return $this->postJson('/api/auth/thirdParty/checkBind', [
            'socialType' => self::LINE,
            'socialTypeValue' => $socialId,
            'name' => 'Sample Person',
            'email' => 'person@example.com',
            'image' => 'https://example.com/sample-picture',
            ...$extra,
        ]);
    }

    /**
     * 完整回應內容。JWT 內的使用者 id 每次加密結果不同，展開成解密後的內容再比較。
     *
     * @return array<string, mixed>
     */
    private function comparableBody(TestResponse $response): array
    {
        $body = (array) $response->json();
        if (isset($body['data']['jwt'])) {
            $jwt = app(JwtTokenService::class);
            $claims = (array) $jwt->decodeVerified($body['data']['jwt']);
            $claims['user']['id'] = $jwt->decryptSubject(JwtTokenService::SUBJECT_USER, $claims['user']['id']);
            $this->assertSame(1, $claims['user']['id']);
            $body['data']['jwt'] = $claims;
        }

        return $body;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function records(): array
    {
        $records = [];
        foreach (File::glob($this->logDirectory.'/social-verification-*.log') as $file) {
            foreach (array_filter(explode("\n", File::get($file))) as $line) {
                $records[] = json_decode(trim(Str::after($line, 'social_login.verification')), true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $records;
    }

    private function clearLogs(): void
    {
        Log::forgetChannel('social_verification');
        File::delete(File::glob($this->logDirectory.'/social-verification-*.log'));
    }
}
