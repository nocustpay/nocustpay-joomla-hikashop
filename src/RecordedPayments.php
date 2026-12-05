<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

final class RecordedPayments
{
    public static function markerFor(string $paymentId, string $status): string
    {
        return sprintf('NoCustPay payment %s: %s.', $paymentId, $status);
    }

    public function contains(int $orderId, string $marker): bool
    {
        $database = Factory::getContainer()->get(DatabaseInterface::class);
        $pattern = '%' . addcslashes($marker, '%_\\') . '%';

        $query = $database->getQuery(true)
            ->select('COUNT(*)')
            ->from($database->quoteName('#__hikashop_history'))
            ->where($database->quoteName('history_order_id') . ' = :orderId')
            ->where($database->quoteName('history_data') . ' LIKE :pattern')
            ->bind(':orderId', $orderId, ParameterType::INTEGER)
            ->bind(':pattern', $pattern);

        return (int) $database->setQuery($query)->loadResult() > 0;
    }
}
