<?php

declare(strict_types=1);

namespace NoCustPayHikashop;

use Joomla\CMS\Factory;

final class PlainResponse
{
    public static function send(int $status, string $body): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
        Factory::getApplication()->close();
        exit;
    }
}
