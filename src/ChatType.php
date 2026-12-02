<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

enum ChatType: string
{
    case Private = 'private';
    case Bot = 'bot';
    case Group = 'group';
    case Channel = 'channel';
}
