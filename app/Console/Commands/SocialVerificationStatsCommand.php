<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Social\Enums\SocialVerifyModeEnum;
use App\Domain\Social\Enums\SocialVerifyResultEnum;
use App\Domain\Social\Services\SocialVerificationRecorder;
use Illuminate\Console\Command;

class SocialVerificationStatsCommand extends Command
{
    protected $signature = 'social:verification-stats {--days=14 : 統計最近幾天（含今天）} {--provider=line : line／google／other}';

    protected $description = '顯示第三方登入 id_token 驗證的每日分類次數';

    public function handle(): int
    {
        $this->showSettings();

        $provider = (string) $this->option('provider');
        $from = now()->subDays(max(1, (int) $this->option('days')) - 1)->toDateString();
        $results = array_map(static fn (SocialVerifyResultEnum $result): string => $result->value, SocialVerifyResultEnum::cases());

        /** @var array<string, array<string, int>> $counts */
        $counts = [];
        $total = array_fill_keys([...$results, 'max_ms'], 0);
        foreach ($this->logFiles() as $date => $file) {
            if ($date < $from) {
                continue;
            }
            foreach ($this->entries($file) as $entry) {
                $result = (string) ($entry['result'] ?? '');
                if (($entry['provider'] ?? '') !== $provider || ! in_array($result, $results, true)) {
                    continue;
                }
                $duration = (int) ($entry['duration_ms'] ?? 0);
                $counts[$date] ??= array_fill_keys([...$results, 'max_ms'], 0);
                $counts[$date][$result]++;
                $counts[$date]['max_ms'] = max($counts[$date]['max_ms'], $duration);
                $total[$result]++;
                $total['max_ms'] = max($total['max_ms'], $duration);
            }
        }

        if ($counts === []) {
            $this->info("{$from} 起沒有 {$provider} 的驗證紀錄。");

            return self::SUCCESS;
        }

        ksort($counts);
        $rows = array_map(static fn (string $date, array $row): array => [$date, ...array_values($row)], array_keys($counts), $counts);
        $this->table(['date', ...$results, 'max_ms'], [...$rows, ['total', ...array_values($total)]]);

        return self::SUCCESS;
    }

    private function showSettings(): void
    {
        $configured = config('services.social_login.verify_mode');
        $mode = SocialVerifyModeEnum::resolve($configured, (bool) config('services.social_login.verify_token', true));

        $this->line('目前模式：'.$mode->value);
        if (SocialVerifyModeEnum::isInvalid($configured)) {
            $this->warn('SOCIAL_LOGIN_VERIFY_MODE 的值無法辨識，請改為 off、observe 或 enforce。');
        }
        $this->line('LINE_LOGIN_CHANNEL_ID：'.(trim((string) config('services.line_login.channel_id', '')) === '' ? '未設定' : '已設定'));
    }

    /**
     * @return array<string, string> 日期 => 檔案路徑
     */
    private function logFiles(): array
    {
        $path = pathinfo((string) config('logging.channels.'.SocialVerificationRecorder::CHANNEL.'.path'));
        $files = [];
        foreach (glob($path['dirname'].'/'.$path['filename'].'-*.log') ?: [] as $file) {
            if (preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $file, $matches) === 1) {
                $files[$matches[1]] = $file;
            }
        }

        return $files;
    }

    /**
     * @return iterable<int, array<string, mixed>>
     */
    private function entries(string $file): iterable
    {
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $position = strpos($line, SocialVerificationRecorder::MESSAGE.' ');
            if ($position === false) {
                continue;
            }
            $entry = json_decode(trim(substr($line, $position + strlen(SocialVerificationRecorder::MESSAGE))), true);
            if (is_array($entry)) {
                yield $entry;
            }
        }
    }
}
