<?php

namespace SytxLabs\ErrorLogger\Logging\Handlers;

use DateTimeImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Monolog\Formatter\FormatterInterface;
use Monolog\Formatter\HtmlFormatter;
use Monolog\Handler\FingersCrossed\ErrorLevelActivationStrategy;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\HandlerInterface;
use Monolog\Handler\NoopHandler;
use Monolog\Handler\ProcessableHandlerInterface;
use Monolog\Handler\ProcessableHandlerTrait;
use Monolog\Handler\SymfonyMailerHandler;
use Monolog\Handler\WhatFailureGroupHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use SytxLabs\ErrorLogger\Enums\EmailLimitSentInterval;
use SytxLabs\ErrorLogger\Enums\ErrorLogEmailPriority;
use SytxLabs\ErrorLogger\Support\Config;
use SytxLabs\ErrorLogger\Support\FormatterResolver;

class EmailHandler implements HandlerInterface, ProcessableHandlerInterface
{
    use ProcessableHandlerTrait;

    private HandlerInterface $handler;
    private ?EmailLimitSentInterval $limitSentInterval = null;

    public function __construct(string $subject, Level $level)
    {
        if (config('error-logger.email.drive', 'log') === 'log' || (config('error-logger.email.drive') === null && config('mail.default', 'log') === 'log')) {
            $this->handler = new NoopHandler();
            return;
        }
        $email = $this->setRecipient(new Email());
        if ($email === null) {
            $this->handler = new NoopHandler();
            return;
        }
        $this->limitSentInterval = EmailLimitSentInterval::active();
        if ($this->limitSentInterval->isExited()) {
            $this->handler = new NoopHandler();
            if ($this->limitSentInterval->sendEmergencyLog()) {
                $email = $this->setFrom($email);
                $email = $this->setReplyTo($email)->subject('Error Logger Email Limit Exceeded')->priority(ErrorLogEmailPriority::High->getPriority());
                $mailHandler = new SymfonyMailerHandler(Mail::driver($this->driver())->getSymfonyTransport(), $email, Level::Critical);
                $mailHandler->setFormatter($this->formatter());
                $handler = new WhatFailureGroupHandler([new FingersCrossedHandler($mailHandler, new ErrorLevelActivationStrategy(Level::Critical))]);
                $handler->handle(new LogRecord(
                    datetime: new DateTimeImmutable(),
                    channel: 'error-logger',
                    level: Level::Critical,
                    message: 'The email limit for error logging has been exceeded. Further emails will be suppressed until the limit interval resets.',
                    context: [
                        'limit' => Config::int('error-logger.email.limit_sent.max_sent', 500),
                        'now' => $this->limitSentInterval->collect()->count(),
                        'interval_type' => $this->limitSentInterval->value,
                        'interval' => Config::int('error-logger.email.limit_sent.interval', 1),
                    ],
                    extra: []
                ));
            }
            return;
        }
        $email = $this->setFrom($email);
        $email = $this->setReplyTo($email)->subject(Str::limit($subject, Config::int('error-logger.email.max_subject_length', 75)))
            ->priority((ErrorLogEmailPriority::tryFrom(Config::string('error-logger.email.priority', ErrorLogEmailPriority::Normal->value)) ?? ErrorLogEmailPriority::Normal)->getPriority());
        $driver = $this->driver();
        if ($driver === 'log') {
            $this->handler = new NoopHandler();
            return;
        }
        $mailHandler = new SymfonyMailerHandler(Mail::driver($driver)->getSymfonyTransport(), $email, $level);
        $mailHandler->setFormatter($this->formatter());
        $this->handler = new WhatFailureGroupHandler([new FingersCrossedHandler($mailHandler, new ErrorLevelActivationStrategy($level))]);
    }

    public function isHandling(LogRecord $record): bool
    {
        return $this->handler->isHandling($record);
    }

    public function handle(LogRecord $record): bool
    {
        if (count($this->processors) > 0) {
            $record = $this->processRecord($record);
        }
        $result = $this->handler->handle($record);
        if ($result) {
            $this->limitSentInterval?->recordSent();
        }
        return $result;
    }

    public function handleBatch(array $records): void
    {
        foreach ($records as $record) {
            $this->handle($record);
        }
    }

    public function close(): void
    {
        $this->handler->close();
    }

    private function formatter(): FormatterInterface
    {
        return FormatterResolver::resolve(config('error-logger.email.formatter'), static fn () => new HtmlFormatter('Y-m-d H:i:s'));
    }

    private function driver(): string
    {
        return Config::string('error-logger.email.drive', Config::string('mail.default', 'log'));
    }

    private function setRecipient(Email $email): ?Email
    {
        $recipients = config('error-logger.email.to', []);
        if (is_string($recipients)) {
            $parts = preg_split('/[;,]/', $recipients);
            $recipients = $parts === false ? [$recipients] : $parts;
        }
        if (!is_array($recipients)) {
            return null;
        }
        foreach ($recipients as $recipient) {
            $address = $this->toAddress($recipient);
            if ($address !== null) {
                $email->addTo($address);
            }
        }
        return $email->getTo() === [] ? null : $email;
    }

    private function setFrom(Email $email): Email
    {
        return $email->from($this->toAddress(config('error-logger.email.from')) ?? $this->defaultSender());
    }

    private function setReplyTo(Email $email): Email
    {
        return $email->replyTo($this->toAddress(config('error-logger.email.reply_to')) ?? $this->defaultSender());
    }

    private function defaultSender(): Address
    {
        return new Address(Config::string('mail.from.address'), Config::string('mail.from.name'));
    }

    /**
     * Accepts "mail@example.com" or ['address' => 'mail@example.com', 'name' => 'Name'].
     */
    private function toAddress(mixed $value): ?Address
    {
        if (is_string($value)) {
            $value = ['address' => $value];
        }
        if (!is_array($value)) {
            return null;
        }
        $address = $value['address'] ?? null;
        if (!is_string($address) || trim($address) === '') {
            return null;
        }
        $name = $value['name'] ?? null;
        return new Address(trim($address), is_string($name) ? trim($name) : '');
    }
}
