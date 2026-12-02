<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Event;

final readonly class MessagesDeleted
{
    /** @param list<int> $messageIds */
    public function __construct(public int $chatId, public array $messageIds)
    {
    }
}
