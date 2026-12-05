<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Closure;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

final class OrderLock
{
    private const TIMEOUT_SECONDS = 10;

    /**
     * @param Closure(): void $work
     */
    public function holding(int $orderId, Closure $work): bool
    {
        $database = Factory::getContainer()->get(DatabaseInterface::class);
        $name = $database->quote('nocustpay_' . IncomingWebhook::PLATFORM . '_' . $orderId);

        if ((int) $database->setQuery('SELECT GET_LOCK(' . $name . ', ' . self::TIMEOUT_SECONDS . ')')->loadResult() !== 1) {
            return false;
        }

        try {
            $work();
        } finally {
            $database->setQuery('SELECT RELEASE_LOCK(' . $name . ')')->loadResult();
        }

        return true;
    }
}
