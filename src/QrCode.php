<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use chillerlan\QRCode\QRCode as Generator;
use chillerlan\QRCode\QROptions;
use Pam\TelegramWeb\Exception\TelegramWebException;
use Pam\TelegramWeb\Support\CompactTerminalQrOutput;

/** Reads the login QR drawn by Telegram Web and renders it for a terminal. */
final class QrCode
{
    /** Decodes a PNG (as exported by the bridge) into the tg://login?token=… link. */
    public static function decode(string $png): string
    {
        if ($png === '') {
            throw new TelegramWebException('QR image is empty.');
        }
        try {
            $link = (string) (new Generator(new QROptions(['readerUseImagickIfAvailable' => false])))->readFromBlob($png);
        } catch (\Throwable $error) {
            throw new TelegramWebException('Unable to read the Telegram Web QR code: ' . $error->getMessage(), 0, $error);
        }
        if (!str_starts_with($link, 'tg://login?token=')) {
            throw new TelegramWebException('The QR code is not a Telegram login link.');
        }

        return $link;
    }

    public static function render(string $data, string $indent = '  '): string
    {
        if ($data === '') {
            throw new \InvalidArgumentException('QR data cannot be empty.');
        }
        $output = (new Generator(new QROptions([
            'outputInterface' => CompactTerminalQrOutput::class,
            'textLineStart' => $indent,
        ])))->render($data);
        if (!is_string($output)) {
            throw new \RuntimeException('Terminal QR renderer returned an invalid value.');
        }

        return $output;
    }
}
