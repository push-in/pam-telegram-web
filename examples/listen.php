<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\QrCodeReceived;
use Pam\TelegramWeb\Event\Ready;

$client = new Client();

$client->onQrCode(static function (QrCodeReceived $event): void {
    echo "\n\nOpen Telegram > Settings > Devices > Link Desktop Device\n\n";
    echo $event->terminal(), "\n";
});

$client->onReady(static function (Ready $event) use ($client): void {
    echo "\n✓ Telegram connected as {$event->me?->name()}. Recent chats:\n";
    foreach ($client->getChats(5) as $chat) {
        echo "  {$chat->title} ({$chat->unreadCount} unread)\n";
    }
    echo "Waiting for messages...\n";
});

$client->onMessage(static function (MessageReceived $event): void {
    $message = $event->message;
    echo "[{$message->chatId}] {$message->fromName}: {$message->text}\n";
    if (!$message->outgoing && strtolower($message->text) === 'ping') {
        $message->reply('pong');
    }
});

$client->run();
