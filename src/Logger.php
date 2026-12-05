<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Joomla\CMS\Log\Log;

final class Logger
{
    private const CATEGORY = 'nocustpay';

    private static bool $registered = false;

    public function __construct(private readonly Settings $settings)
    {
        if (self::$registered) {
            return;
        }

        Log::addLogger(['text_file' => 'nocustpay.log.php'], Log::ALL, [self::CATEGORY]);
        self::$registered = true;
    }

    public function error(string $message): void
    {
        Log::add($message, Log::ERROR, self::CATEGORY);
    }

    public function debug(string $message): void
    {
        if (! $this->settings->isDebug()) {
            return;
        }

        Log::add($message, Log::DEBUG, self::CATEGORY);
    }
}
