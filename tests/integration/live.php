<?php

declare(strict_types=1);

/*
 * Exercises every v0.2 operation against a logged-in session, inside your own
 * Saved Messages only, and deletes what it sent. Read-only for every other chat.
 *
 *   PAM_TGW_SESSION=/path/to/.pam-telegram-web/session pam tests/integration/live.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use Pam\TelegramWeb\ChatAction;
use Pam\TelegramWeb\ChatType;
use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\ClientOptions;
use Pam\TelegramWeb\Event\MessageEdited;
use Pam\TelegramWeb\Event\MessagesDeleted;
use Pam\TelegramWeb\MediaType;
use Pam\TelegramWeb\Message;

$session = getenv('PAM_TGW_SESSION') ?: throw new RuntimeException('Set PAM_TGW_SESSION.');
$client = new Client(new ClientOptions(sessionDirectory: $session));
$client->onQrCode(static fn () => throw new RuntimeException('The session is not logged in.'));

$events = ['edited' => 0, 'deleted' => 0];
$client->onMessageEdited(static function (MessageEdited $event) use (&$events): void {
    $events['edited']++;
});
$client->onMessagesDeleted(static function (MessagesDeleted $event) use (&$events): void {
    $events['deleted'] += count($event->messageIds);
});

$step = static function (string $name, Closure $run): mixed {
    $started = microtime(true);
    try {
        $result = $run();
        printf("  ✓ %-28s %5.1f s\n", $name, microtime(true) - $started);

        return $result;
    } catch (Throwable $error) {
        printf("  ✗ %-28s %s\n", $name, $error->getMessage());

        return null;
    }
};

$sent = [];
try {
    $client->waitUntilReady(90);
    $me = $client->getMe()->id;
    echo "Logged in. Testing in Saved Messages.\n";

    $text = $step('send text', static function () use ($client, $me, &$sent) {
        $message = $client->sendMessage($me, 'PAM Telegram Web live test ' . date('c')) ?? throw new RuntimeException('no sent message returned');
        $sent[] = $message->id;

        return $message;
    });
    if ($text instanceof Message) {
        $step('reply', static function () use ($text, &$sent) {
            $reply = $text->reply('reply test') ?? throw new RuntimeException('no reply returned');
            $sent[] = $reply->id;
            $reply->replyToId === $text->id || throw new RuntimeException("reply points to {$reply->replyToId}");
        });
        $step('edit', static fn () => $text->edit('PAM Telegram Web live test (edited)'));
        $step('react', static fn () => $text->react('👍'));
        $step('remove reaction', static fn () => $text->react(null));
        $step('forward', static function () use ($client, $text, $me) {
            $client->forwardMessages($me, [$text->id], $me);
        });
    }

    $png = (static function (): string {
        $image = imagecreatetruecolor(320, 200);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 32, 201, 151));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    $photo = $step('send photo', static function () use ($client, $me, $png, &$sent) {
        $message = $client->sendFileContents($me, $png, 'test.png', 'photo test') ?? throw new RuntimeException('no message returned');
        $sent[] = $message->id;
        $message->mediaType === MediaType::Photo || throw new RuntimeException('sent as ' . ($message->mediaType->value ?? 'nothing'));

        return $message;
    });
    if ($photo instanceof Message) {
        $step('download photo', static function () use ($photo) {
            $size = getimagesizefromstring($photo->download()->contents);
            ($size[0] ?? 0) === 320 || throw new RuntimeException('unexpected image');
        });
    }

    $bytes = random_bytes(8 * 1024 * 1024); // two chunks each way
    $document = $step('send 8 MB document', static function () use ($client, $me, $bytes, &$sent) {
        $message = $client->sendFileContents($me, $bytes, 'random.bin', 'document test') ?? throw new RuntimeException('no message returned');
        $sent[] = $message->id;

        return $message;
    });
    if ($document instanceof Message) {
        $step('download document', static function () use ($document, $bytes) {
            $file = $document->download();
            hash_equals(hash('sha256', $bytes), hash('sha256', $file->contents)) || throw new RuntimeException('bytes differ');
            $file->name === 'random.bin' || throw new RuntimeException("named {$file->name}");
        });
    }

    $step('typing', static fn () => $client->sendChatAction($me, ChatAction::Typing));
    $step('mark as read', static fn () => $client->markAsRead($me));
    $step('resolve @telegram (channel)', static fn () => $client->resolveUsername('telegram') < 0 || throw new RuntimeException('not a channel'));
    $step('members of a group (read)', static function () use ($client) {
        foreach ($client->getChats(30) as $chat) {
            if ($chat->type === ChatType::Group) {
                echo '    ', count($chat->members(20)), " members read\n";

                return;
            }
        }
        echo "    no group in the first 30 chats\n";
    });

    // Forwarded copies are found in the history.
    foreach ($client->getMessages($me, 10) as $message) {
        if (!in_array($message->id, $sent, true) && str_starts_with($message->text, 'PAM Telegram Web live test')) {
            $sent[] = $message->id;
        }
    }
} finally {
    if ($sent !== []) {
        $step('delete ' . count($sent) . ' test messages', static fn () => $client->deleteMessages($me ?? 0, $sent));
    }
    $client->pump(3);
    printf("  events: %d edited, %d deleted\n", $events['edited'], $events['deleted']);
    $client->close();
}
