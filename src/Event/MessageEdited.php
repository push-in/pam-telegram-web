<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Event;

use Pam\TelegramWeb\Message;

final readonly class MessageEdited
{
    public function __construct(public Message $message)
    {
    }
}
