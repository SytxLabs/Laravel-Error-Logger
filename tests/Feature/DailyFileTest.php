<?php

namespace SytxLabs\ErrorLogger\Tests\Feature;

use Illuminate\Support\Carbon;
use Monolog\Level;
use Orchestra\Testbench\TestCase;
use SytxLabs\ErrorLogger\ErrorLoggerServiceProvider;
use SytxLabs\ErrorLogger\Logging\LogManager;

class DailyFileTest extends TestCase
{
    private string $expectedPath = '';

    protected function getPackageProviders($app): array
    {
        return [ErrorLoggerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['error-logger.types' => ['daily_file'], 'error-logger.daily_file.days' => 1, 'error-logger.deduplicate.enabled' => false]);
    }

    protected function tearDown(): void
    {
        if ($this->expectedPath !== '' && file_exists($this->expectedPath)) {
            unlink($this->expectedPath);
        }
        parent::tearDown();
    }

    private function assertLogWritten(): void
    {
        (new LogManager(app()))->log(Level::Error, 'daily message');

        $this->assertFileExists($this->expectedPath);
        $this->assertStringContainsString('daily message', (string) file_get_contents($this->expectedPath));
    }

    public function testItUsesAnAbsolutePathAsGiven(): void
    {
        $prefix = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'error-logger-daily-' . uniqid('', true);
        config(['error-logger.daily_file.path' => $prefix . '_{timespan}.log']);
        $this->expectedPath = $prefix . '_' . Carbon::now()->format('Y-m-d') . '.log';

        $this->assertLogWritten();
    }

    public function testItResolvesARelativePathAgainstTheStorageDirectory(): void
    {
        $name = 'error-logger-daily-' . uniqid('', true);
        config(['error-logger.daily_file.path' => 'logs/' . $name . '_{timespan}.log']);
        $this->expectedPath = storage_path('logs/' . $name . '_' . Carbon::now()->format('Y-m-d') . '.log');

        $this->assertLogWritten();
    }
}
