<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\QrCodeReceived;
use Pam\TelegramWeb\Event\Ready;

$client = new Client();

echo "Starting Telegram Web…\n";

$client->onQrCode(static function (QrCodeReceived $event): void {
    echo "\033[2J\033[H"; // a new QR replaces the old one every ~30 s
    echo "Open Telegram on your phone > Settings > Devices > Link Desktop Device\n\n";
    echo $event->terminal(), "\n";
});

$client->onPasswordRequired(static function () use ($client): void {
    echo "\nTwo-step verification password: ";
    system('stty -echo');
    $password = fgets(STDIN);
    system('stty echo');
    echo "\n";
    if ($password === false) {
        return; // Ctrl+C while typing
    }
    $client->submitPassword(rtrim($password, "\r\n"));
});

$client->onReady(static function (Ready $event) use ($client): void {
    echo "\033[2J\033[H✓ Telegram connected as {$event->me?->name()}\n\nRecent chats:\n";
    foreach ($client->getChats(10) as $chat) {
        printf("  %-8s %3d unread  %s\n", $chat->type->value, $chat->unreadCount, $chat->title);
    }
    echo "\nWaiting for messages… (Ctrl+C to stop)\n";
});

$client->onMessage(static function (MessageReceived $event): void {
    $message = $event->message;
    $who = $message->outgoing ? 'you' : ($message->fromName ?? (string) $message->fromId);
    $chat = $message->chatTitle ?? (string) $message->chatId;
    $text = $message->text !== '' ? $message->text : ($message->hasMedia ? '[media]' : '');
    echo "[{$chat}] {$who}: {$text}\n";
});

$client->onLoggedOut(static function () use ($client): void {
    echo "\n✗ Telegram ended this session (Settings > Devices). Run again to log in.\n";
    $client->stop();
});

try {
    $client->run();
} finally {
    $client->close();
    echo "\nBye. The login stays saved in .pam-telegram-web/\n";
}
