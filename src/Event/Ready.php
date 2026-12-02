<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Event;

use Pam\TelegramWeb\User;

final readonly class Ready
{
    public function __construct(public ?User $me)
    {
    }
}
