<?php

namespace SytxLabs\ErrorLogger\Logging\Handlers\ProcessingHandler;

use InvalidArgumentException;
use LogicException;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Utils;
use SytxLabs\ErrorLogger\Logging\Handlers\Formatter\DiscordFormatter;
use SytxLabs\ErrorLogger\Support\Config;
use SytxLabs\ErrorLogger\Support\DiscordWebhook;
use SytxLabs\ErrorLogger\Support\FormatterResolver;
use UnexpectedValueException;

class DiscordProcessingHandler extends AbstractProcessingHandler
{
    protected ?string $url = null;
    protected ?DiscordWebhook $discordWebhook = null;
    private ?string $errorMessage = null;

    public function __construct(int|Level|string $level, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $url = Config::string('error-logger.discord.webhook_url');
        if (trim($url) === '') {
            throw new InvalidArgumentException('Discord Webhook URL is not set.');
        }
        $this->url = $url;
        $this->discordWebhook = new DiscordWebhook($url);
    }

    public function close(): void
    {
        if ($this->discordWebhook !== null) {
            $this->discordWebhook = null;
        }
        $this->url = null;
        parent::close();
    }

    protected function write(LogRecord $record): void
    {
        $url = $this->url;
        if ($url === null || trim($url) === '') {
            throw new LogicException('Missing discord webhook url, the webhook can not be opened. This may be caused by a premature call to close().' . Utils::getRecordMessageForException($record));
        }
        $this->errorMessage = null;
        set_error_handler([$this, 'customErrorHandler']);
        try {
            $discordWebhook = $this->discordWebhook = new DiscordWebhook($url);
            $avatar = Config::string('error-logger.discord.avatar_url');
            if ($avatar !== '') {
                $this->discordWebhook->setAvatar($avatar);
            }
            $this->discordWebhook->setUsername(Config::string('error-logger.discord.username', Config::string('app.name')) . ' Log');
            $this->discordWebhook->setColor(match ($record->level) {
                Level::Emergency, Level::Error, Level::Critical, Level::Alert => '#dc3545',
                Level::Warning => '#ffc107',
                Level::Notice => '#17a2b8',
                Level::Info => '#28a745',
                Level::Debug => '#6c757d',
            });
            $this->discordWebhook->setTitle($record->level->name . ' Log');
            $this->setFormatter(FormatterResolver::resolve(config('error-logger.discord.formatter'), fn () => new DiscordFormatter('Y-m-d H:i:s', $this->discordWebhook)));
            $this->discordWebhook->setTxt(FormatterResolver::formatAsString($this->getFormatter(), $record));
            if (!$discordWebhook->sendEmbed($record->datetime->format('c'))) {
                throw new UnexpectedValueException(sprintf('The discord webhook "%s" could not be opened: '.$this->errorMessage, $url) . Utils::getRecordMessageForException($record));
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
