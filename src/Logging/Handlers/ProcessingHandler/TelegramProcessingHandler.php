<?php

namespace SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler;

use InvalidArgumentException;
use LogicException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Utils;
use SytxLabs\ErrorLogger\Logging\Handlers\Formatter\IssueFormatter;
use SytxLabs\ErrorLogger\Support\Config;
use SytxLabs\ErrorLogger\Support\FormatterResolver;
use SytxLabs\ErrorLogger\Support\Telegram;
use UnexpectedValueException;

class TelegramProcessingHandler extends AbstractProcessingHandler
{
    protected ?string $chatId = null;
    protected ?string $apiToken = null;
    protected ?Telegram $telegram = null;
    private ?string $errorMessage = null;

    public function __construct(int|Level|string $level, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $chatId = Config::string('error-logger.telegram.chat_id');
        $apiToken = Config::string('error-logger.telegram.token');
        if (trim($chatId) === '' || trim($apiToken) === '') {
            throw new InvalidArgumentException('Telegram chat ID and API token must be set in the configuration file.');
        }
        $this->chatId = $chatId;
        $this->apiToken = $apiToken;
        $this->telegram = new Telegram($apiToken, $chatId);
    }

    /**
     * @inheritDoc
     */
    public function close(): void
    {
        if ($this->telegram !== null) {
            $this->telegram = null;
        }
        $this->chatId = null;
        $this->apiToken = null;
        parent::close();
    }

    protected function write(LogRecord $record): void
    {
        $chatId = $this->chatId;
        $apiToken = $this->apiToken;
        if ($chatId === null || $apiToken === null || trim($chatId) === '' || trim($apiToken) === '') {
            throw new LogicException('Missing Telegram chat ID or API token. This may be caused by a premature call to close().' . Utils::getRecordMessageForException($record));
        }
        $this->errorMessage = null;
        set_error_handler([$this, 'customErrorHandler']);
        try {
            $telegram = $this->telegram = new Telegram($apiToken, $chatId);
            $this->setFormatter(FormatterResolver::resolve(config('error-logger.telegram.formatter'), static fn () => new IssueFormatter('d.m.Y H:i:s T')));
            $message = Config::string('app.name', 'Laravel') . ' Log' . PHP_EOL . $record->level->name . ' Log' . PHP_EOL
                . PHP_EOL . FormatterResolver::formatAsString($this->getFormatter(), $record) . PHP_EOL . PHP_EOL . $record->datetime->format('Y-m-d H:i:s');
            if (!$telegram->send($message)) {
                throw new UnexpectedValueException(sprintf('Failed to send Telegram Message: %s. ', $this->errorMessage) . Utils::getRecordMessageForException($record));
            }
        } finally {
            restore_error_handler();
        }
    }

    /** @noinspection PhpUnusedParameterInspection */
    public function customErrorHandler(int $code, string $msg): bool
    {
        $this->errorMessage = $msg;
        return true;
    }
}
