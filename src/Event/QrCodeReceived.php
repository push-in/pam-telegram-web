<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Event;

use Pam\TelegramWeb\QrCode;

/** A new login QR: scan it in Telegram > Settings > Devices > Link Desktop Device. */
final readonly class QrCodeReceived
{
    public function __construct(
        /** tg://login?token=… (expires in about 30 seconds; a new event follows). */
        public string $link,
    ) {
    }

    public function terminal(): string
    {
        return QrCode::render($this->link);
    }
}
