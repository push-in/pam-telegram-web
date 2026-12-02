<?php

declare(strict_types=1);

// Unauthenticated smoke test: opens Telegram Web with a throwaway profile and
// waits for a decodable login QR. Run with: pam tests/integration/qr.php

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\ClientOptions;
use Pam\TelegramWeb\Event\QrCodeReceived;

$profile = sys_get_temp_dir() . '/pam-telegram-web-qr-' . bin2hex(random_bytes(4));
$client = new Client(new ClientOptions(sessionDirectory: $profile));
$link = null;
$client->onQrCode(static function (QrCodeReceived $event) use (&$link): void {
    $link = $event->link;
});

$started = microtime(true);
try {
    $client->run(static function () use (&$link, $started): bool {
        return $link !== null || microtime(true) - $started > 60;
    });
} finally {
    $client->close();
    // Chromium helpers may still be flushing the throwaway profile for a moment.
    for ($attempt = 0; $attempt < 10 && is_dir($profile); ++$attempt) {
        exec('rm -rf ' . escapeshellarg($profile) . ' 2>/dev/null');
        is_dir($profile) && usleep(300_000);
    }
}

if ($link === null) {
    fwrite(STDERR, "FAIL: no login QR within 60 s\n");
    exit(1);
}
printf("OK: login QR decoded in %.1f s (%s…)\n", microtime(true) - $started, substr($link, 0, 22));
echo (new QrCodeReceived($link))->terminal(), "\n";
