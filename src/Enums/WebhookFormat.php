<?php

namespace SytxLabs\ErrorLogger\Enums;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LogicException;
use Monolog\LogRecord;
use SimpleXMLElement;
use Stringable;

enum WebhookFormat: string
{
    case Json = 'json';
    case Form = 'form';
    case Xml = 'xml';
    case None = 'none';

    /**
     * @param list<string>|string|null $secret
     */
    public function send(string $url, string $method, ?string $secretType, array|string|null $secret, LogRecord $record): void
    {
        $method = strtolower($method);
        match ($this) {
            self::Json => $this->request($this->setSecretHeader(Http::asJson(), $secretType, $secret), $method, $url, $this->payload($record)),
            self::Form => $this->request($this->setSecretHeader(Http::asForm(), $secretType, $secret), $method, $url, $this->payload($record)),
            self::Xml => $this->request($this->setSecretHeader(Http::withBody($this->toXml($record), 'text/xml'), $secretType, $secret), $method, $url),
            self::None => $this->request($this->setSecretHeader(Http::withHeaders([]), $secretType, $secret), $method, $url),
        };
    }

    /**
     * @param list<string>|string|null $secret
     */
    private function setSecretHeader(PendingRequest $http, ?string $secretType, array|string|null $secret): PendingRequest
    {
        if ($secretType === null || $secret === null) {
            return $http;
        }
        $secretType = strtolower($secretType);
        return match (true) {
            $secretType === 'bearer' && is_string($secret) => $http->withToken($secret),
            $secretType === 'basic' && is_array($secret) && count($secret) === 2 => $http->withBasicAuth($secret[0], $secret[1]),
            default => $http
        };
    }

    /**
     * @param array<string, mixed> $data
     */
    private function request(PendingRequest $http, string $method, string $url, array $data = []): void
    {
        match ($method) {
            'get' => $http->get($url, $data),
            'head' => $http->head($url, $data),
            'post' => $http->post($url, $data),
            'put' => $http->put($url, $data),
            'patch' => $http->patch($url, $data),
            'delete' => $http->delete($url, $data),
            default => throw new InvalidArgumentException(sprintf('Unsupported webhook method "%s".', $method)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(LogRecord $record): array
    {
        return [
            'message' => $record->message,
            'time' => $record->datetime->format('Y-m-d H:i:s'),
            'channel' => $record->channel,
            'level' => $record->level->getName(),
            'context' => $record->context,
            'extra' => $record->extra,
        ];
    }

    private function toXml(LogRecord $record): string
    {
        if (!extension_loaded('simplexml')) {
            throw new LogicException('The SimpleXML extension is required to send logs in XML format.');
        }
        $xml = new SimpleXMLElement('<record/>');
        $xml->addChild('message', $this->escapeXml($record->message));
        $xml->addChild('time', $record->datetime->format('Y-m-d H:i:s'));
        $xml->addChild('channel', $this->escapeXml($record->channel));
        $xml->addChild('level', $record->level->getName());
        $context = $xml->addChild('context');
        foreach ($record->context as $key => $value) {
            $context?->addChild((string) $key, $this->escapeXml($this->toXmlValue($value)));
        }
        $extra = $xml->addChild('extra');
        foreach ($record->extra as $key => $value) {
            $extra?->addChild((string) $key, $this->escapeXml($this->toXmlValue($value)));
        }
        $xmlString = $xml->asXML();
        if (!is_string($xmlString)) {
            throw new LogicException('Failed to convert XML to string.');
        }
        return $xmlString;
    }

    private function escapeXml(?string $value): ?string
    {
        return $value === null ? null : htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function toXmlValue(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_scalar($value), $value instanceof Stringable => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        };
    }
}
