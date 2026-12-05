<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

final class IncomingWebhook
{
    public const PLATFORM = 'hikashop';

    /**
     * @return list<string>
     */
    public static function secretsFor(string $paymentType): array
    {
        $database = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $database->getQuery(true)
            ->select($database->quoteName('payment_params'))
            ->from($database->quoteName('#__hikashop_payment'))
            ->where($database->quoteName('payment_type') . ' = :paymentType')
            ->bind(':paymentType', $paymentType);

        $secrets = [];
        foreach ($database->setQuery($query)->loadColumn() as $serialized) {
            $params = hikashop_unserialize((string) $serialized);
            $secret = is_object($params) ? trim((string) ($params->webhook_secret ?? '')) : '';
            if ($secret !== '') {
                $secrets[] = $secret;
            }
        }

        return array_values(array_unique($secrets));
    }

    public static function savedParamsOf(int $paymentId): ?object
    {
        if ($paymentId <= 0) {
            return null;
        }

        $database = Factory::getContainer()->get(DatabaseInterface::class);
        $query = $database->getQuery(true)
            ->select($database->quoteName('payment_params'))
            ->from($database->quoteName('#__hikashop_payment'))
            ->where($database->quoteName('payment_id') . ' = :paymentId')
            ->bind(':paymentId', $paymentId, ParameterType::INTEGER);

        $params = hikashop_unserialize((string) $database->setQuery($query)->loadResult());

        return is_object($params) ? $params : null;
    }
}
