<?php

namespace SytxLabs\ErrorLogger\Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Orchestra\Testbench\TestCase;
use SytxLabs\ErrorLogger\ErrorLoggerServiceProvider;
use SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler\WebhookProcessingHandler;
use SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler\WhatsappProcessingHandler;
use UnexpectedValueException;

class ProcessingHandlerTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [ErrorLoggerServiceProvider::class];
    }

    private function record(string $message = 'handler message'): LogRecord
    {
        return new LogRecord(new JsonSerializableDateTimeImmutable(true), 'testing', Level::Error, $message, ['user' => 5]);
    }

    private function currentErrorHandler(): mixed
    {
        $handler = set_error_handler(null);
        restore_error_handler();
        return $handler;
    }

    private function configureWebhook(string $method = 'POST'): void
    {
        config(['error-logger.webhook' => [
            'url' => 'https://example.test/hook',
            'format' => 'xml',
            'method' => $method,
            'secret_type' => null,
            'secret' => null,
        ]]);
    }

    public function testWhatsappSendsPhoneNumberAndApiKeyInTheRightParameters(): void
    {
        Http::fake();
        config(['error-logger.whatsapp' => [['phone_number' => '49123456', 'api_token' => 'secret-key']]]);

        (new WhatsappProcessingHandler(Level::Debug))->handle($this->record());

        Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), 'phone=49123456')
            && str_contains($request->url(), 'apikey=secret-key'));
    }

    public function testWhatsappReportsTheNumberWhenSendingFails(): void
    {
        Http::fake(['*' => Http::response('', 500)]);
        config(['error-logger.whatsapp' => [['phone_number' => '49123456', 'api_token' => 'secret-key']]]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Failed to send Whatsapp Message to Number: 49123456');

        (new WhatsappProcessingHandler(Level::Debug))->handle($this->record());
    }

    public function testWebhookSendsXmlAsRequestBody(): void
    {
        Http::fake();
        $this->configureWebhook();

        (new WebhookProcessingHandler(Level::Debug))->handle($this->record('webhook message'));

        Http::assertSent(static fn (Request $request): bool => $request->method() === 'POST'
            && str_starts_with($request->header('Content-Type')[0] ?? '', 'text/xml')
            && str_starts_with($request->body(), '<?xml')
            && str_contains($request->body(), '<message>webhook message</message>')
            && str_contains($request->body(), '<user>5</user>'));
    }

    public function testWebhookRejectsUnsupportedMethods(): void
    {
        Http::fake();
        $this->configureWebhook('TRACE');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported webhook method "trace".');

        (new WebhookProcessingHandler(Level::Debug))->handle($this->record());
    }

    public function testErrorHandlerIsRestoredAfterWriting(): void
    {
        Http::fake();
        $this->configureWebhook();
        $before = $this->currentErrorHandler();

        (new WebhookProcessingHandler(Level::Debug))->handle($this->record());

        $this->assertSame($before, $this->currentErrorHandler());
    }

    public function testErrorHandlerIsRestoredWhenWritingFails(): void
    {
        Http::fake();
        $this->configureWebhook('TRACE');
        $before = $this->currentErrorHandler();

        try {
            (new WebhookProcessingHandler(Level::Debug))->handle($this->record());
            $this->fail('Expected an exception for the unsupported method.');
        } catch (InvalidArgumentException) {
        }

        $this->assertSame($before, $this->currentErrorHandler());
    }
}
