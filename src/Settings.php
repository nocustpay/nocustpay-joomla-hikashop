<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use NoCustPay\Client;

final class Settings
{
    public const VERSION = '1.0.0';
    public const DEFAULT_VERIFIED_STATUS = 'confirmed';
    public const DEFAULT_HOLD_STATUS = 'pending';
    public const DEFAULT_INVALID_STATUS = 'cancelled';
    public const SECRET_KEYS = ['api_key', 'webhook_secret'];

    public function __construct(private readonly object $params)
    {
    }

    public function isSandbox(): bool
    {
        return (bool) ($this->params->sandbox ?? false);
    }

    public function isDebug(): bool
    {
        return (bool) ($this->params->debug ?? false);
    }

    public function webhookSecret(): string
    {
        return $this->text('webhook_secret');
    }

    public function verifiedStatus(): string
    {
        return $this->text('verified_status') ?: self::DEFAULT_VERIFIED_STATUS;
    }

    public function holdStatus(): string
    {
        return $this->text('hold_status') ?: self::DEFAULT_HOLD_STATUS;
    }

    public function invalidStatus(): string
    {
        return $this->text('invalid_status') ?: self::DEFAULT_INVALID_STATUS;
    }

    public function client(): Client
    {
        return Client::make($this->text('api_key'), $this->isSandbox());
    }

    public function returnKeyFor(int $orderId): string
    {
        return hash_hmac('sha256', 'return:' . $orderId, $this->text('api_key') . '|' . $this->webhookSecret());
    }

    public function acceptsReturnKey(int $orderId, string $key): bool
    {
        return $key !== '' && $this->webhookSecret() !== '' && hash_equals($this->returnKeyFor($orderId), $key);
    }

    private function text(string $name): string
    {
        $value = $this->params->{$name} ?? '';

        return is_string($value) ? trim($value) : '';
    }
}
