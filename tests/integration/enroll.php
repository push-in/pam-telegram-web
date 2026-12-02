<?php

declare(strict_types=1);

// Interactive login: shows the QR in the terminal, then lists a few chats.
// Run with: pam tests/integration/enroll.php [session-directory]

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\ClientOptions;
use Pam\TelegramWeb\Event\QrCodeReceived;
use Pam\TelegramWeb\Event\Ready;

$client = new Client(new ClientOptions(sessionDirectory: $argv[1] ?? null));
$client
    ->onQrCode(static function (QrCodeReceived $event): void {
        echo "\n\nTelegram > Settings > Devices > Link Desktop Device\n\n", $event->terminal(), "\n";
    })
    ->onPasswordRequired(static function () use ($client): void {
        echo "\nTwo-step verification password: ";
        system('stty -echo');
        $password = trim((string) fgets(STDIN));
        system('stty echo');
        echo "\n";
        $client->submitPassword($password);
    })
    ->onReady(static function (Ready $event): void {
        echo "\n✓ Logged in as ", $event->me?->name() ?? '?', "\n";
    });

try {
    $client->waitUntilReady(300);
    foreach ($client->getChats(10) as $chat) {
        printf("%14d  %-8s %3d unread  %s\n", $chat->id, $chat->type->value, $chat->unreadCount, $chat->title);
    }
} finally {
    $client->close();
}
