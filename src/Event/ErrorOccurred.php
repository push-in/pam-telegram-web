<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Event;

/** A listener threw; run() keeps going when an onError listener is registered. */
final readonly class ErrorOccurred
{
    public function __construct(public \Throwable $error, public object $event)
    {
    }
}
