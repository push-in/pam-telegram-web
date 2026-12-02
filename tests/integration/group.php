<?php

declare(strict_types=1);

/*
 * Creates a new group that only you are in and exercises the client there:
 * text, reply, edit, reactions, photo, video, file, downloads, forward, delete,
 * members, invite link, leave and join back. The group and its messages stay,
 * so you can look at them; delete the group in Telegram when you are done.
 *
 *   PAM_TGW_SESSION=/path/to/.pam-telegram-web/session pam tests/integration/group.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use Pam\TelegramWeb\ChatAction;
use Pam\TelegramWeb\ChatType;
use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\ClientOptions;
use Pam\TelegramWeb\Event\MessageEdited;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\MessagesDeleted;
use Pam\TelegramWeb\MediaType;
use Pam\TelegramWeb\Message;

$session = getenv('PAM_TGW_SESSION') ?: throw new RuntimeException('Set PAM_TGW_SESSION.');
$client = new Client(new ClientOptions(sessionDirectory: $session));
$client->onQrCode(static fn () => throw new RuntimeException('The session is not logged in.'));

$group = 0;
$seen = ['received' => 0, 'edited' => 0, 'deleted' => 0];
$client->onMessage(static function (MessageReceived $event) use (&$seen, &$group): void {
    $event->message->chatId === $group && $seen['received']++;
});
$client->onMessageEdited(static function (MessageEdited $event) use (&$seen, &$group): void {
    $event->message->chatId === $group && $seen['edited']++;
});
$client->onMessagesDeleted(static function (MessagesDeleted $event) use (&$seen, &$group): void {
    $event->chatId === $group && $seen['deleted']++;
});

$failures = 0;
$step = static function (string $name, Closure $run) use (&$failures): mixed {
    $started = microtime(true);
    try {
        $result = $run();
        printf("  ✓ %-34s %5.1f s%s\n", $name, microtime(true) - $started, is_string($result) ? "  {$result}" : '');

        return $result;
    } catch (Throwable $error) {
        $failures++;
        printf("  ✗ %-34s %s\n", $name, $error->getMessage());

        return null;
    }
};
$expect = static function (bool $condition, string $problem): void {
    $condition || throw new RuntimeException($problem);
};

try {
    $client->waitUntilReady(90);
    $me = $client->getMe();

    $title = 'PAM Telegram Web · test';
    $created = null;
    foreach ($client->getChats(50) as $chat) {
        if ($chat->type === ChatType::Group && $chat->title === $title) {
            $created = $chat->id;
            echo "  reusing the test group\n";
            break;
        }
    }
    $created ??= $step('create group', static fn () => $client->createGroup($title, 'Created by pam-telegram-web tests/integration/group.php'));
    if (!is_int($created)) {
        exit(1);
    }
    $group = $created;
    echo "  group id {$group}\n";
    $client->pump(2);

    $step('group is in the chat list', static function () use ($client, $group, $expect) {
        foreach ($client->getChats(20) as $chat) {
            if ($chat->id === $group) {
                $expect($chat->type === ChatType::Group, "listed as {$chat->type->value}");

                return $chat->title;
            }
        }
        throw new RuntimeException('not listed');
    });
    $step('members (only you)', static function () use ($client, $group, $me, $expect) {
        $members = $client->getMembers($group);
        $expect(count($members) === 1 && $members[0]->id === $me->id, count($members) . ' members');
    });

    $step('typing…', static fn () => $client->sendChatAction($group, ChatAction::Typing));
    $hello = $step('send text', static fn () => $client->sendMessage($group, '👋 Hello from PAM Telegram Web') ?? throw new RuntimeException('no message'));
    if ($hello instanceof Message) {
        $step('reply', static function () use ($hello, $expect) {
            $reply = $hello->reply('This is a reply.') ?? throw new RuntimeException('no message');
            $expect($reply->replyToId === $hello->id, 'reply points elsewhere');
        });
        $step('edit', static fn () => $hello->edit('👋 Hello from PAM Telegram Web (edited)'));
        $step('react 🔥', static fn () => $hello->react('🔥'));
    }

    $png = (static function (): string {
        $image = imagecreatetruecolor(640, 360);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 13, 17, 23));
        foreach ([[60, 120], [180, 220], [300, 160], [420, 280], [540, 300]] as [$x, $h]) {
            imagefilledrectangle($image, $x, 330 - $h, $x + 60, 330, (int) imagecolorallocate($image, 32, 201, 151));
        }
        imagestring($image, 5, 24, 20, 'PAM Telegram Web - photo test', (int) imagecolorallocate($image, 230, 237, 243));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    })();
    $step('upload photo action', static fn () => $client->sendChatAction($group, ChatAction::UploadPhoto));
    $photo = $step('send photo', static function () use ($client, $group, $png, $expect) {
        $message = $client->sendFileContents($group, $png, 'chart.png', 'A photo sent from PHP') ?? throw new RuntimeException('no message');
        $expect($message->mediaType === MediaType::Photo, 'sent as ' . ($message->mediaType->value ?? 'nothing'));

        return $message;
    });
    if ($photo instanceof Message) {
        $step('download photo', static function () use ($photo, $expect) {
            $size = getimagesizefromstring($photo->download()->contents) ?: [0, 0];
            $expect($size[0] === 640, 'wrong size');

            return "{$size[0]}x{$size[1]}";
        });
        $step('forward photo in the group', static fn () => $photo->forwardTo($photo->chatId));
    }

    $video = sys_get_temp_dir() . '/pam-tgw-test-' . bin2hex(random_bytes(3)) . '.mp4';
    exec('ffmpeg -hide_banner -loglevel error -f lavfi -i testsrc=size=640x360:rate=25 -f lavfi -i sine=frequency=440 -t 3 -pix_fmt yuv420p -c:v h264_nvenc -c:a aac -shortest -movflags +faststart -y ' . escapeshellarg($video) . ' 2>/dev/null', result_code: $code);
    if ($code !== 0) {
        exec('ffmpeg -hide_banner -loglevel error -f lavfi -i testsrc=size=640x360:rate=25 -f lavfi -i sine=frequency=440 -t 3 -pix_fmt yuv420p -c:a aac -shortest -movflags +faststart -y ' . escapeshellarg($video) . ' 2>/dev/null', result_code: $code);
    }
    if ($code === 0 && is_file($video)) {
        $step('send video', static function () use ($client, $group, $video, $expect) {
            $message = $client->sendFile($group, $video, 'A 3 s video sent from PHP') ?? throw new RuntimeException('no message');
            $expect($message->mediaType === MediaType::Video, 'sent as ' . ($message->mediaType->value ?? 'nothing'));
        });
        unlink($video);
    } else {
        echo "  - send video                         skipped (no ffmpeg)\n";
    }

    $bytes = random_bytes(8 * 1024 * 1024);
    $document = $step('send 8 MB file', static fn () => $client->sendFileContents($group, $bytes, 'random-8mb.bin', 'An 8 MB file') ?? throw new RuntimeException('no message'));
    if ($document instanceof Message) {
        $step('download file, same bytes', static function () use ($document, $bytes, $expect) {
            $file = $document->download();
            $expect(hash_equals(hash('sha256', $bytes), hash('sha256', $file->contents)), 'bytes differ');
        });
    }
    $step('send file as document', static function () use ($client, $group, $png, $expect) {
        $message = $client->sendFileContents($group, $png, 'chart.png', 'Same image, as a file', ['asDocument' => true]) ?? throw new RuntimeException('no message');
        $expect($message->mediaType === MediaType::Document && $message->fileName === 'chart.png', 'not a document');
    });

    $step('delete a message for everyone', static function () use ($client, $group) {
        $doomed = $client->sendMessage($group, 'This message will be deleted.') ?? throw new RuntimeException('no message');
        $doomed->delete();
    });

    $step('history', static function () use ($client, $group, $expect) {
        $types = [];
        foreach ($client->getMessages($group, 30) as $message) {
            $types[] = $message->mediaType->value ?? ($message->text === '' ? 'service' : 'text');
        }
        $expect(count($types) >= 8, count($types) . ' messages');

        return implode(', ', array_count_values($types) === [] ? [] : array_map(
            static fn (string $type, int $count): string => "{$count} {$type}",
            array_keys(array_count_values($types)),
            array_count_values($types),
        ));
    });
    $step('mark as read', static fn () => $client->markAsRead($group));

    $link = $step('invite link', static fn () => $client->inviteLink($group));
    if (is_string($link)) {
        $step('leave the group', static fn () => $client->leave($group));
        $step('join back by invite link', static function () use ($client, $link, $group, $me, $expect) {
            $expect($client->join($link) === $group, 'joined another chat');
            $ids = array_map(static fn ($user) => $user->id, $client->getMembers($group));
            $expect(in_array($me->id, $ids, true), 'not a member');
        });
        $step('send after joining back', static fn () => $client->sendMessage($group, '✅ Back in the group. All tests done.') ?? throw new RuntimeException('no message'));
    }

    $client->pump(3);
    printf("  events in the group: %d received, %d edited, %d deletions\n", $seen['received'], $seen['edited'], $seen['deleted']);
    echo $failures === 0 ? "All good.\n" : "{$failures} failed.\n";
} finally {
    $client->close();
}
