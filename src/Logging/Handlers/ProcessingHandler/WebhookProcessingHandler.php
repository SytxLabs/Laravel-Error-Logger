<?php

namespace SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler;

use InvalidArgumentException;
use LogicException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Utils;
use SytxLabs\ErrorLogger\Enums\WebhookFormat;
use SytxLabs\ErrorLogger\Support\Config;

class WebhookProcessingHandler extends AbstractProcessingHandler
{
    protected ?string $url = null;
    protected ?string $secretType = null;
    /** @var list<string>|string|null */
    protected array|string|null $secret = null;
    protected string $method = 'POST';
    private WebhookFormat $format;
    private ?string $errorMessage = null;

    public function __construct(int|Level|string $level, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $url = Config::string('error-logger.webhook.url');
        if (trim($url) === '') {
            throw new InvalidArgumentException('Webhook URL is not set.');
        }
        $this->url = $url;
        $secretType = Config::string('error-logger.webhook.secret_type');
        $this->secretType = $secretType === '' ? null : $secretType;
        $secret = config('error-logger.webhook.secret');
        $this->secret = match (true) {
            is_string($secret) => $secret,
            is_array($secret) => array_map(static fn (mixed $part): string => is_scalar($part) ? (string) $part : '', array_values($secret)),
            default => null,
        };
        $this->method = Config::string('error-logger.webhook.method', 'POST');
        $this->format = WebhookFormat::tryFrom(strtolower(Config::string('error-logger.webhook.format', 'json'))) ?? WebhookFormat::Json;
    }

    public function close(): void
    {
        $this->url = null;
        $this->secretType = null;
        $this->secret = null;
        $this->method = 'POST';
        $this->format = WebhookFormat::Json;
        parent::close();
    }

    protected function write(LogRecord $record): void
    {
        $url = $this->url;
        if ($url === null || trim($url) === '') {
            throw new LogicException('Missing webhook url, the webhook can not be opened. This may be caused by a premature call to close().' . Utils::getRecordMessageForException($record));
        }
        $this->errorMessage = null;
        set_error_handler([$this, 'customErrorHandler']);
        try {
            $this->format->send($url, $this->method, $this->secretType, $this->secret, $record);
            // @phpstan-ignore notIdentical.alwaysFalse (customErrorHandler() sets it while send() runs)
            if ($this->errorMessage !== null) {
                throw new LogicException('Failed to send webhook: ' . $this->errorMessage . Utils::getRecordMessageForException($record));
            }
        } finally {
            restore_error_handler();
        }
    }

    /** @noinspection PhpUnusedParameterInspection */
    public function customErrorHandler(int $errno, string $errStr): bool
    {
        $this->errorMessage = $errStr;
        return true;
    }
}
