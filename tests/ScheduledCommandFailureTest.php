<?php

declare(strict_types=1);

namespace Bisual\Monitor\Tests;

use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ScheduledCommandFailureTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/bisual-monitor-test-'.bin2hex(random_bytes(8));
        mkdir($this->directory, 0700);
        touch($this->directory.'/requests');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') as $path) {
            unlink($path);
        }
        rmdir($this->directory);
    }

    public function test_schedule_reports_the_original_exception_in_each_process(): void
    {
        $process = $this->artisan('schedule:run');
        $status = $process->run();
        self::assertSame(0, $status, $process->getOutput().$process->getErrorOutput());

        $deadline = microtime(true) + 10;
        do {
            $reports = $this->reports();
            if (count($reports) >= 12) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);

        $by_slug = [];
        foreach ($reports as $report) {
            $by_slug[$report['slug']][] = $report;
        }
        self::assertCount(12, $reports);

        $expected_failures = [
            'test:foreground' => 'Foreground command failed',
            'test:background' => 'Background command failed',
            'test:other-background' => 'Other background command failed',
            'test:callback' => 'Scheduled callback failed',
        ];
        foreach ($expected_failures as $slug => $message) {
            self::assertSame(['start', 'error'], array_column($by_slug[$slug], 'action'));
            $error = $by_slug[$slug][1];
            self::assertSame($message, $error['error']);
            self::assertMatchesRegularExpression('/'.preg_quote($message, '/').' in [^\n]+\/artisan:\d+/', $error['error_stacktrace']);
            self::assertStringContainsString('#0 ', $error['error_stacktrace']);
        }
        self::assertStringContainsString('Caused by: LogicException: Underlying test error', $by_slug['test:foreground'][1]['error_stacktrace']);
        self::assertStringNotContainsString('private command argument', $by_slug['test:foreground'][1]['error_stacktrace']);
        self::assertSame(['start', 'error'], array_column($by_slug['test:exit-code'], 'action'));
        self::assertSame('Scheduled command failed with exit code 7', $by_slug['test:exit-code'][1]['error']);
        self::assertSame(['start', 'end'], array_column($by_slug['test:success'], 'action'));
        self::assertSame('Scheduled output', $by_slug['test:success'][1]['output']);
        self::assertArrayNotHasKey('test:disabled', $by_slug);
    }

    public function test_manual_artisan_failure_is_not_reported(): void
    {
        $process = $this->artisan('test:foreground', 'argument');

        $status = $process->run();
        self::assertSame(1, $status, $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString('Foreground command failed', $process->getOutput().$process->getErrorOutput());
        self::assertSame([], $this->reports());
    }

    private function artisan(string ...$arguments): Process
    {
        $laravel_vendor_dirs = array_keys(array_filter(
            ClassLoader::getRegisteredLoaders(),
            fn (ClassLoader $loader): bool => $loader->findFile(Application::class) !== false,
        ));
        self::assertNotEmpty($laravel_vendor_dirs);

        return new Process([PHP_BINARY, __DIR__.'/Fixtures/artisan', ...$arguments], env: [
            'APP_ENV' => 'production',
            'APP_PACKAGES_CACHE' => $this->directory.'/packages.php',
            'APP_SERVICES_CACHE' => $this->directory.'/services.php',
            'BISUAL_MONITOR_ENABLED' => 'true',
            'BISUAL_MONITOR_COMPANY_UUID' => 'test-company',
            'BISUAL_MONITOR_COMPANY_PRODUCT_UUID' => 'test-product',
            'BISUAL_MONITOR_HOST' => 'https://monitor.example.test',
            'MONITOR_TEST_AUTOLOAD' => $laravel_vendor_dirs[0].'/autoload.php',
            'MONITOR_TEST_OUTPUT' => $this->directory.'/output',
            'MONITOR_TEST_REQUESTS' => $this->directory.'/requests',
        ]);
    }

    /** @return list<array<string, string>> */
    private function reports(): array
    {
        $path = $this->directory.'/requests';
        if (! is_file($path)) {
            return [];
        }

        $file = fopen($path, 'rb');
        flock($file, LOCK_SH);
        $contents = trim(stream_get_contents($file));
        fclose($file);

        return $contents === '' ? [] : array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", $contents));
    }
}
