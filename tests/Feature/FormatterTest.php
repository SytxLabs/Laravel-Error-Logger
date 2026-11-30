<?php

namespace SytxLabs\ErrorLogger\Tests\Feature;

use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use stdClass;
use SytxLabs\ErrorLogger\ErrorLoggerServiceProvider;
use SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler\WhatsappProcessingHandler;
use SytxLabs\ErrorLogger\Logging\LogManager;
use SytxLabs\ErrorLogger\Support\FormatterResolver;
use SytxLabs\ErrorLogger\Tests\Fixtures\AbstractFormatterStub;
use SytxLabs\ErrorLogger\Tests\Fixtures\MarkerFormatter;
use SytxLabs\ErrorLogger\Tests\Fixtures\RequiredArgumentFormatter;

class FormatterTest extends TestCase
{
    private string $logPath = '';

    protected function getPackageProviders($app): array
    {
        return [ErrorLoggerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->logPath = sys_get_temp_dir() . '/error-logger-formatter-' . uniqid('', true) . '.log';
        config(['error-logger.types' => ['file'], 'error-logger.file.path' => $this->logPath, 'error-logger.deduplicate.enabled' => false]);
    }

    protected function tearDown(): void
    {
        if ($this->logPath !== '' && file_exists($this->logPath)) {
            unlink($this->logPath);
        }
        parent::tearDown();
    }

    private function logLine(): string
    {
        (new LogManager(app()))->log(Level::Error, 'formatter message');
        $this->assertFileExists($this->logPath);
        return (string) file_get_contents($this->logPath);
    }

    public function testItUsesTheDefaultFormatterWhenNoneIsConfigured(): void
    {
        $this->assertStringContainsString('formatter message', $this->logLine());
        $this->assertStringNotContainsString('MARKER', $this->logLine());
    }

    public function testItUsesAFormatterConfiguredAsClassName(): void
    {
        config(['error-logger.file.formatter' => MarkerFormatter::class]);

        $this->assertStringContainsString('MARKER formatter message', $this->logLine());
    }

    public function testItUsesAFormatterConfiguredAsInstance(): void
    {
        config(['error-logger.file.formatter' => new MarkerFormatter('INSTANCE')]);

        $this->assertStringContainsString('INSTANCE formatter message', $this->logLine());
    }

    public function testItUsesAFormatterConfiguredAsClosure(): void
    {
        config(['error-logger.file.formatter' => static fn () => new MarkerFormatter('CLOSURE')]);

        $this->assertStringContainsString('CLOSURE formatter message', $this->logLine());
    }

    public function testItSupportsMonologFormattersWithADifferentConstructor(): void
    {
        config(['error-logger.file.formatter' => JsonFormatter::class]);

        $this->assertStringContainsString('"message":"formatter message"', $this->logLine());
    }

    public function testItFallsBackToTheDefaultFormatterOnInvalidConfiguration(): void
    {
        config(['error-logger.file.formatter' => 'Not\\A\\Formatter']);

        $this->assertStringContainsString('formatter message', $this->logLine());
    }

    public function testTheResolverFallsBackForUnusableValues(): void
    {
        $default = static fn (): LineFormatter => new LineFormatter();

        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(null, $default));
        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(stdClass::class, $default));
        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(42, $default));
        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(static fn () => 'not a formatter', $default));
        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(static fn () => throw new RuntimeException('boom'), $default));
    }

    public function testTheResolverReturnsConfiguredFormatters(): void
    {
        $default = static fn (): LineFormatter => new LineFormatter();
        $instance = new MarkerFormatter();

        $this->assertSame($instance, FormatterResolver::resolve($instance, $default));
        $this->assertInstanceOf(MarkerFormatter::class, FormatterResolver::resolve(MarkerFormatter::class, $default));
        $this->assertInstanceOf(MarkerFormatter::class, FormatterResolver::resolve(static fn () => new MarkerFormatter(), $default));
    }

    public function testItResolvesClassNamesThroughTheContainer(): void
    {
        app()->bind(MarkerFormatter::class, static fn () => new MarkerFormatter('BOUND'));
        config(['error-logger.file.formatter' => MarkerFormatter::class]);

        $this->assertStringContainsString('BOUND formatter message', $this->logLine());
    }

    public function testTheResolverFallsBackForClassNamesItCannotBuild(): void
    {
        $default = static fn (): LineFormatter => new LineFormatter();

        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(RequiredArgumentFormatter::class, $default));
        $this->assertInstanceOf(LineFormatter::class, FormatterResolver::resolve(AbstractFormatterStub::class, $default));
    }

    public function testWhatsappHandlerIgnoresOptionKeysInItsConfiguration(): void
    {
        config(['error-logger.whatsapp' => [
            ['phone_number' => '+490000000', 'api_token' => 'token'],
            'level' => 'debug',
            'formatter' => MarkerFormatter::class,
            'deduplicate' => ['enabled' => false],
        ]]);

        $handler = new WhatsappProcessingHandler(Level::Debug);

        $this->assertTrue($handler->isHandling(new LogRecord(new JsonSerializableDateTimeImmutable(true), 'testing', Level::Error, 'message')));
    }
}
