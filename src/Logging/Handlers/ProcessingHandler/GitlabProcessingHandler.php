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
use SytxLabs\ErrorLogger\Support\GitLab;
use UnexpectedValueException;

class GitlabProcessingHandler extends AbstractProcessingHandler
{
    protected ?string $url = null;
    protected ?string $apiKey = null;
    protected ?GitLab $gitLab = null;
    private ?string $errorMessage = null;

    public function __construct(int|Level|string $level, bool $bubble = true)
    {
        parent::__construct($level, $bubble);
        $url = Config::string('error-logger.gitlab.url');
        $apiKey = Config::string('error-logger.gitlab.token');
        if (trim($url) === '' || trim($apiKey) === '') {
            throw new InvalidArgumentException('GitLab repository URL and API token must be set in the configuration file.');
        }
        $this->url = $url;
        $this->apiKey = $apiKey;
        $this->gitLab = new GitLab($url, $apiKey);
    }

    /**
     * @inheritDoc
     */
    public function close(): void
    {
        if ($this->gitLab !== null) {
            $this->gitLab = null;
        }
        $this->url = null;
        $this->apiKey = null;
        parent::close();
    }

    protected function write(LogRecord $record): void
    {
        $url = $this->url;
        $apiKey = $this->apiKey;
        if ($url === null || $apiKey === null || trim($url) === '' || trim($apiKey) === '') {
            throw new LogicException('Missing GitLab repository URL or API token. This may be caused by a premature call to close().' . Utils::getRecordMessageForException($record));
        }
        $this->errorMessage = null;
        set_error_handler([$this, 'customErrorHandler']);
        try {
            $gitLab = $this->gitLab = new GitLab($url, $apiKey);
            $this->setFormatter(FormatterResolver::resolve(config('error-logger.gitlab.formatter'), static fn () => new IssueFormatter('d.m.Y H:i:s T')));
            if (!$gitLab->openIssue($record->message . ' - ' . $record->datetime->format('d.m.Y H:i:s T'), FormatterResolver::formatAsString($this->getFormatter(), $record))) {
                throw new UnexpectedValueException(sprintf('The gitlab issue "%s" could not be opened: '.$this->errorMessage, $url) . Utils::getRecordMessageForException($record));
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
