<?php

namespace SytxLabs\ErrorLogger\Tests\Feature;

use Monolog\Level;
use Orchestra\Testbench\TestCase;
use SytxLabs\ErrorLogger\ErrorLoggerServiceProvider;
use SytxLabs\ErrorLogger\Logging\LogManager;

class ErrorLoggerTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ErrorLoggerServiceProvider::class];
    }

    public function testItLogsWorkingDebug(): void
    {
        $this->expectNotToPerformAssertions();
        $logger = new LogManager(app());

        $logger->log(Level::Debug, 'message');
    }

    public function testItLogsWorkingError(): void
    {
        $this->expectNotToPerformAssertions();
        $logger = new LogManager(app());

        $logger->log(Level::Error, 'message');
    }
}
