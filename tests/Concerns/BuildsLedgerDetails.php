<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Domain\Gemini\Services\GeminiService;
use App\Domain\Wallet\Services\WalletCurrencyConverter;
use App\Domain\Webhook\Services\LineWebhookJobService;
use App\Infrastructure\Persistence\Eloquent\Repositories\LineWebhookJobRepository;
use App\Jobs\NotificationFCM;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;

/**
 * 多幣別金額測試共用：建立帳本與明細、固定當天匯率、取得實際送出的訊息文字（不會真的送出）。
 */
trait BuildsLedgerDetails
{
    use BuildsAuthFixtures;

    /**
     * @param  array<int, int>  $memberIds
     */
    protected function createLedger(string $unit, int $decimalPlaces, array $memberIds, string $title = '旅行'): void
    {
        $this->createUser(1, 'owner');
        $this->createWallet(1, 1);
        DB::table('wallets')->where('id', 1)->update([
            'title' => $title,
            'unit' => $unit,
            'properties' => json_encode(['unitConfigurable' => true, 'decimalPlaces' => $decimalPlaces]),
        ]);
        foreach ($memberIds as $index => $memberId) {
            $this->createWalletUser($memberId, 1, $index === 0 ? 1 : null, $index === 0);
        }
        DB::table('wallet_users')->where('id', $memberIds[0])->update(['notify_enable' => 1]);
    }

    /**
     * @param  array<string, mixed>  $overrides  users 為分攤成員
     */
    protected function addDetail(int $id, float|int $value, string $unit, array $overrides = []): void
    {
        $users = $overrides['users'] ?? [10, 20];
        unset($overrides['users']);

        DB::table('wallet_details')->insert(array_merge([
            'id' => $id,
            'wallet_id' => 1,
            'type' => 2,
            'payment_wallet_user_id' => 10,
            'title' => 'detail-'.$id,
            'symbol_operation_type_id' => 2,
            'select_all' => 0,
            'is_personal' => 0,
            'value' => $value,
            'unit' => $unit,
            'rates' => null,
            'splits' => '[]',
            'date' => '2026-12-20',
            'created_by' => 10,
            'updated_by' => 10,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
        foreach ($users as $userId) {
            DB::table('wallet_detail_wallet_user')->insert(['wallet_detail_id' => $id, 'wallet_user_id' => $userId]);
        }
    }

    /**
     * @param  array<string, float|int>|null  $rates  null 代表匯率服務連不上
     */
    protected function fakeCurrentRates(?array $rates): void
    {
        config(['services.exchangeRate.domain' => 'https://rates.test/']);
        Cache::flush();
        Http::fake(['rates.test/*' => $rates === null
            ? Http::failedConnection()
            : Http::response(['date' => '2026-12-27', 'rates' => $rates])]);
    }

    /**
     * LINE /calculate 實際回覆的文字。
     */
    protected function lineSettlementMessage(): string
    {
        Cache::put('line_connected_wallet_1', 1);
        $message = '';
        $repository = Mockery::mock(LineWebhookJobRepository::class, [app(WalletCurrencyConverter::class)])->makePartial();
        $repository->shouldReceive('startLoading');
        $repository->shouldReceive('findUserIdByLineUserId')->andReturn(1);
        $repository->shouldReceive('replyText')->once()->andReturnUsing(function (string $token, string $text) use (&$message): void {
            $message = $text;
        });

        (new LineWebhookJobService($repository, Mockery::mock(GeminiService::class)))->relayWebhook([
            'events' => [[
                'type' => 'message',
                'replyToken' => 'reply',
                'source' => ['userId' => 'U1'],
                'message' => ['type' => 'text', 'text' => '/calculate'],
            ]],
        ]);

        return $message;
    }

    /**
     * 每月自動結算排入佇列的推播文字；帳本名稱必須是上個月。
     */
    protected function monthlySettlementMessage(): string
    {
        Bus::fake([NotificationFCM::class]);
        config(['wallet.auto_wallet.user_id' => 1]);
        $this->artisan('command:auto_calculate_wallet')->assertSuccessful();

        return $this->pushedMessage();
    }

    protected function pushedMessage(): string
    {
        $job = Bus::dispatched(NotificationFCM::class)->sole();

        return (fn (): string => $this->message)->call($job);
    }
}
