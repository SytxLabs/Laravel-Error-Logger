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
use SytxLabs\ErrorLogger\Support\Github;
use UnexpectedValueException;

class GithubProcessingHandler extends AbstractProcessingHandler
{
    protected ?string $url = null;
    protected ?string $apiKey = null;
    protected ?Github $github = null;
    private ?string $errorMessage = null;

    public function __construct(int|Level|string $level, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $url = Config::string('error-logger.github.url');
        $apiKey = Config::string('error-logger.github.token');
        if (trim($url) === '') {
            throw new InvalidArgumentException('GitHub repository URL must be set in the configuration file.');
        }
        $this->url = $url;
        $this->apiKey = $apiKey;
        $this->github = new Github($url, $apiKey);
    }

    /**
     * @inheritDoc
     */
    public function close(): void
    {
        if ($this->github !== null) {
            $this->github = null;
        }
        $this->url = null;
        $this->apiKey = null;
        parent::close();
    }

    protected function write(LogRecord $record): void
    {
        $url = $this->url;
        if ($url === null || trim($url) === '') {
            throw new LogicException('Missing GitHub repository URL. This may be caused by a premature call to close().' . Utils::getRecordMessageForException($record));
        }
        $this->errorMessage = null;
        set_error_handler([$this, 'customErrorHandler']);
        try {
            $github = $this->github = new Github($url, $this->apiKey ?? '');
            $this->setFormatter(FormatterResolver::resolve(config('error-logger.github.formatter'), static fn () => new IssueFormatter('d.m.Y H:i:s T')));
            if (!$github->openIssue($record->message . ' - ' . $record->datetime->format('d.m.Y H:i:s T'), FormatterResolver::formatAsString($this->getFormatter(), $record))) {
                throw new UnexpectedValueException(sprintf('The github issue "%s" could not be opened: '.$this->errorMessage, $url) . Utils::getRecordMessageForException($record));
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
