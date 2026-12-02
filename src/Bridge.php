<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

/** @internal */
final class Bridge
{
    public static function source(): string
    {
        $source = file_get_contents(dirname(__DIR__) . '/resources/bridge.js');
        if ($source === false || $source === '') {
            throw new \RuntimeException('Telegram Web bridge script is missing.');
        }

        return $source;
    }
}
