<?php

namespace SytxLabs\ErrorLogger\Logging\Monolog;

use Illuminate\Support\Arr;
use InvalidArgumentException;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\ProcessableHandlerTrait;
use Monolog\JsonSerializableDateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use SytxLabs\ErrorLogger\Enums\ErrorLogType;
use SytxLabs\ErrorLogger\Logging\LogManager;
use SytxLabs\ErrorLogger\Support\Config;

class ErrorLogHandler extends AbstractLogger implements HandlerInterface, ProcessableHandlerInterface
{
    use ProcessableHandlerTrait;

    /**
     * @var HandlerInterface[]
     */
    private array $handlers;

    public function __construct()
    {
        $types = config('error-logger.types');
        if ($types === null || (is_array($types) && count($types) === 0)) {
            throw new InvalidArgumentException('Invalid error log type');
        }
        $replacements = collect([
            'APP_NAME' => Config::string('app.name'),
            'APP_BASEURL' => Config::string('app.url'),
        ]);
        $subject = str_replace($replacements->keys()->map(fn ($k) => '{{' . $k . '}}')->all(), $replacements->values()->all(), '{{APP_NAME}} [%datetime%] %channel%.%level_name%: %message%');
        $this->handlers = [];
        foreach (Arr::wrap($types) as $type) {
            if (!($type instanceof ErrorLogType)) {
                $type = is_string($type) ? ErrorLogType::tryFrom($type) : null;
            }
            if ($type === null) {
                continue;
            }
            $this->handlers[$type->value] = $type->getHandler($subject, LogManager::toMonologLevel(Config::string('error-logger.' . $type->value . '.level', Config::string('error-logger.level', 'debug'))));
        }
        if (count($this->handlers) === 0) {
            throw new InvalidArgumentException('No valid error log types');
        }
    }

    public function isHandling(LogRecord $record): bool
    {
        $handled = false;
        foreach ($this->handlers as $handler) {
            if ($handler->isHandling($record)) {
                $handled = true;
            }
        }
        return $handled;
    }

    public function handle(LogRecord $record, ?int $deduplicate = null): bool
    {
        if (count($this->processors) > 0) {
            $record = $this->processRecord($record);
        }
        $result = false;
        foreach ($this->handlers as $type => $handler) {
            if ($this->isDuplicate($record, $type, $deduplicate)) {
                return false;
            }
            if ($handler->handle($record)) {
                $result = true;
            }
            $this->deduplicateAdd($record, $type, $deduplicate);
        }
        return $result || $this->isHandling($record);
    }

    public function handleBatch(array $records): void
    {
        foreach ($this->handlers as $type => $handler) {
            $records = array_filter($records, fn ($record) => !$this->isDuplicate($record, $type));
            $handler->handleBatch($records);
            foreach ($records as $record) {
                $this->deduplicateAdd($record, $type);
            }
        }
    }

    public function close(): void
    {
        foreach ($this->handlers as $handler) {
            $handler->close();
        }
        unset($this->handlers);
    }

    /**
     * @param array<mixed> $context
     * @param array<mixed> $extra
     */
    public function log($level, string|Stringable $message, array $context = [], array $extra = [], mixed $formatted = null, ?int $deduplicate = null): void
    {
        if (!$level instanceof Level && !is_int($level) && !is_string($level)) {
            throw new InvalidArgumentException('Level must be an int, string or ' . Level::class . ', ' . get_debug_type($level) . ' given.');
        }
        $this->handle(
            new LogRecord(new JsonSerializableDateTimeImmutable(true), Config::string('app.env', 'local'), LogManager::toMonologLevel($level), (string) $message, $context, $extra, $formatted),
            $deduplicate
        );
    }

    public function deduplicateAdd(LogRecord $record, string $handler, ?int $deduplicate = null): void
    {
        $deduplicateConfig = $this->getDeduplicationConfig($handler);
        if (!$deduplicateConfig['enabled'] && $deduplicate === null) {
            return;
        }
        $path = $deduplicateConfig['path'];
        if (!file_exists($path)) {
            $dir = dirname($path);
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $dir));
            }
            touch($path);
        }
        $handle = fopen($path, 'ab');
        if ($handle === false) {
            throw new RuntimeException('Failed to open file for writing: ' . $path);
        }
        fwrite(
            $handle,
            $record->datetime->getTimestamp() . ':' .
            ($record->datetime->getTimestamp() + ($deduplicate ?? $deduplicateConfig['interval'])) . ':' .
            $record->level->getName() . ':' .
            $handler . ':' .
            preg_replace('{[\r\n].*}', '', $record->message) . PHP_EOL
        );
        fclose($handle);
    }

    public function isDuplicate(LogRecord $record, string $handler, ?int $deduplicate = null): bool
    {
        $deduplicateConfig = $this->getDeduplicationConfig($handler);
        if (!$deduplicateConfig['enabled'] && $deduplicate === null) {
            return false;
        }
        $path = $deduplicateConfig['path'];
        if (!file_exists($path)) {
            return false;
        }
        $store = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($store === false) {
            return false;
        }

        $timestampValidity = $record->datetime->getTimestamp();
        $expectedMessage = preg_replace('{[\r\n].*}', '', $record->message);
        $yesterday = time() - 86400;

        $collect = false;

        foreach ($store as $log) {
            $logExploded = explode(':', $log, 5);
            if (count($logExploded) !== 5) {
                continue;
            }
            [$timestamp, $timestampValidTo, $level, $oldHandle, $message] = $logExploded;

            if ($message === $expectedMessage && $oldHandle === $handler && $timestampValidTo > $timestampValidity && $level === $record->level->getName()) {
                return true;
            }

            if ($timestamp < $yesterday) {
                $collect = true;
            }
        }
        if ($collect) {
            $this->deduplicateCollect($handler);
        }
        return false;
    }

    public function deduplicateCollect(string $handler): void
    {
        $deduplicateConfig = $this->getDeduplicationConfig($handler);
        $path = $deduplicateConfig['path'];
        if (!file_exists($path)) {
            return;
        }
        $handle = fopen($path, 'rwb+');
        if ($handle === false) {
            throw new RuntimeException('Failed to open file for reading and writing: ' . $path);
        }
        flock($handle, LOCK_EX);
        $validLogs = [];

        $timestampValidity = time();

        while (!feof($handle)) {
            $log = fgets($handle);
            if (is_string($log) && $log !== '') {
                $logExploded = explode(':', $log, 5);
                if (count($logExploded) > 1) {
                    [, $timestampValidTo] = $logExploded;
                    if ($timestampValidTo >= $timestampValidity) {
                        $validLogs[] = $log;
                    }
                }
            }
        }

        ftruncate($handle, 0);
        rewind($handle);
        foreach ($validLogs as $log) {
            fwrite($handle, $log);
        }
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * @return array{enabled: bool, interval: int, level: string, path: string}
     */
    public function getDeduplicationConfig(string $handler): array
    {
        $defaultConfig = [
            'enabled' => false,
            'interval' => 60,
            'level' => 'debug',
            'path' => storage_path('logs/deduplication.log'),
        ];
        $config = config('error-logger.' . $handler . '.deduplicate', config('error-logger.deduplicate', []));
        if (!is_array($config)) {
            return $defaultConfig;
        }
        $enabled = $config['enabled'] ?? null;
        $interval = $config['interval'] ?? null;
        $level = $config['level'] ?? null;
        $path = $config['path'] ?? null;
        return [
            'enabled' => $enabled === null ? $defaultConfig['enabled'] : filter_var($enabled, FILTER_VALIDATE_BOOLEAN),
            'interval' => is_numeric($interval) ? (int) $interval : $defaultConfig['interval'],
            'level' => is_string($level) ? $level : $defaultConfig['level'],
            'path' => is_string($path) && $path !== '' ? $path : $defaultConfig['path'],
        ];
    }
}
