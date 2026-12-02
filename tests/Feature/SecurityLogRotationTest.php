<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Log sa rotuje po dňoch a drží 14 dní (A5, 1. 12. 2026).
 *
 * `LOG_STACK=single` písal do jedného `storage/logs/laravel.log` bez rotácie —
 * 1. 12. 2026 mal 46 MB. Predvolená hodnota v `config/logging.php` bola `single`,
 * takže aj stroj bez riadku `LOG_STACK` v `.env` skončil rovnako.
 */
class SecurityLogRotationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/hades-log-test-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /** `config/logging.php` vyhodnotený tak, akoby `.env` riadok LOG_STACK / LOG_DAILY_DAYS nemal. */
    private function loggingConfigWithoutEnv(): array
    {
        $keys = ['LOG_STACK', 'LOG_DAILY_DAYS'];
        $saved = [];

        foreach ($keys as $key) {
            $saved[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
        }

        try {
            return require config_path('logging.php');
        } finally {
            foreach ($saved as $key => [$env, $server, $process]) {
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                if ($process !== false) {
                    putenv("{$key}={$process}");
                }
            }
        }
    }

    public function test_default_stack_rotates_daily_and_keeps_fourteen_days(): void
    {
        $config = $this->loggingConfigWithoutEnv();

        $this->assertSame(['daily'], $config['channels']['stack']['channels']);
        $this->assertSame('daily', $config['channels']['daily']['driver']);
        $this->assertSame(14, (int) $config['channels']['daily']['days']);
    }

    public function test_env_example_ships_the_rotating_stack(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        $this->assertMatchesRegularExpression('/^LOG_STACK=daily$/m', $example);
        $this->assertMatchesRegularExpression('/^LOG_DAILY_DAYS=14$/m', $example);
    }

    public function test_default_stack_writes_a_dated_file_not_one_growing_file(): void
    {
        $config = $this->loggingConfigWithoutEnv();
        $config['channels']['daily']['path'] = $this->dir.'/laravel.log';

        config(['logging.channels' => $config['channels']]);
        Log::forgetChannel('stack');
        Log::forgetChannel('daily');

        Log::channel('stack')->warning('rotacia-logu-test');

        $this->assertFileDoesNotExist($this->dir.'/laravel.log');
        $dated = $this->dir.'/laravel-'.now()->format('Y-m-d').'.log';
        $this->assertFileExists($dated);
        $this->assertStringContainsString('rotacia-logu-test', file_get_contents($dated));
    }

    public function test_files_older_than_the_window_are_removed_on_rotation(): void
    {
        $config = $this->loggingConfigWithoutEnv();
        $config['channels']['daily']['path'] = $this->dir.'/laravel.log';

        // 20 starých denných súborov; okno je 14 → po zápise ich má zostať 14 vrátane dnešného
        for ($i = 1; $i <= 20; $i++) {
            file_put_contents($this->dir.'/laravel-'.now()->subDays($i)->format('Y-m-d').'.log', "stary {$i}\n");
        }

        config(['logging.channels' => $config['channels']]);
        Log::forgetChannel('stack');
        Log::forgetChannel('daily');

        Log::channel('stack')->warning('dnes');

        $left = glob($this->dir.'/laravel-*.log');
        $this->assertCount(14, $left);
        $this->assertFileExists($this->dir.'/laravel-'.now()->format('Y-m-d').'.log');
        $this->assertFileDoesNotExist($this->dir.'/laravel-'.now()->subDays(20)->format('Y-m-d').'.log');
    }
}
