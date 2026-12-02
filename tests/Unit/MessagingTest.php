<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Tests\Unit;

use Pam\TelegramWeb\ChatAction;
use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\Event\ErrorOccurred;
use Pam\TelegramWeb\Event\MessageEdited;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\MessagesDeleted;
use Pam\TelegramWeb\MediaType;
use Pam\TelegramWeb\Message;
use Pam\TelegramWeb\Tests\Support\FakeSession;
use PHPUnit\Framework\TestCase;

final class MessagingTest extends TestCase
{
    private FakeSession $session;
    private Client $client;

    protected function setUp(): void
    {
        $this->session = new FakeSession();
        $this->client = new Client(session: $this->session);
        $this->client->initialize();
    }

    public function testSendMessageReturnsTheSentMessage(): void
    {
        $this->session->results['sendText'] = ['_' => 'message', 'id' => 900, 'peerId' => 42, 'message' => 'hi', 'date' => 1, 'pFlags' => ['out' => true]];

        $sent = $this->client->sendMessage(42, 'hi', ['replyTo' => 7, 'silent' => true, 'ignored' => 'x']);

        self::assertSame([42, 'hi', ['replyTo' => 7, 'silent' => true]], $this->session->calls[0]['arguments']);
        self::assertNotNull($sent);
        self::assertSame([900, 42, true], [$sent->id, $sent->chatId, $sent->outgoing]);
    }

    public function testSendFileUploadsInChunksThenSends(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pam-tgw');
        self::assertIsString($path);
        file_put_contents($path, str_repeat('a', 7 * 1024 * 1024));
        try {
            $this->client->sendFile(42, $path, 'report', ['asDocument' => true, 'fileName' => 'report.pdf', 'replyTo' => 3]);
        } finally {
            unlink($path);
        }

        $functions = array_column($this->session->calls, 'function');
        self::assertSame(['bufferAppend', 'bufferAppend', 'sendFile'], $functions);
        $key = $this->session->calls[0]['arguments'][0];
        self::assertSame($key, $this->session->calls[1]['arguments'][0]);
        $first = $this->session->calls[0]['arguments'][1];
        self::assertIsString($first);
        self::assertSame(6 * 1024 * 1024, strlen((string) base64_decode($first, true)));

        [$chatId, $sentKey, $name, $mime, $options] = $this->session->calls[2]['arguments'];
        self::assertSame([42, $key, 'report.pdf'], [$chatId, $sentKey, $name]);
        self::assertSame(['caption' => 'report', 'asDocument' => true, 'replyTo' => 3], $options);
        self::assertIsString($mime);
    }

    public function testSendFileContentsGuessesTheType(): void
    {
        $this->client->sendFileContents(42, 'GIF89a', 'cat.png');

        self::assertSame('image/png', $this->session->calls[1]['arguments'][3]);
    }

    public function testDownloadReadsTheBufferedFile(): void
    {
        $this->session->results['download'] = ['name' => 'a.txt', 'mime' => 'text/plain', 'size' => 5];
        $this->session->results['bufferRead'] = base64_encode('hello');

        $file = $this->client->downloadMedia(-100, 12);

        self::assertSame(['a.txt', 'text/plain', 'hello', 5], [$file->name, $file->mimeType, $file->contents, $file->size()]);
        self::assertSame([-100, 12], array_slice($this->session->calls[0]['arguments'], 0, 2));
        self::assertSame('bufferDrop', $this->lastCall()['function']);

        $directory = sys_get_temp_dir() . '/pam-tgw-' . bin2hex(random_bytes(3));
        mkdir($directory);
        $saved = $file->saveTo($directory);
        self::assertSame('hello', file_get_contents($saved));
        unlink($saved);
        rmdir($directory);
    }

    public function testMessageActionsCallTheBridge(): void
    {
        $this->session->results['inputPeer'] = ['_' => 'inputPeerUser', 'user_id' => 42, 'access_hash' => '1'];
        $message = Message::fromPayload($this->client, ['_' => 'message', 'id' => 5, 'peer_id' => ['_' => 'peerUser', 'user_id' => 42], 'message' => 'x', 'date' => 1]);

        $message->edit('y');
        $message->delete();
        $message->forwardTo(-77);
        $message->react('👍');
        $message->react(null);
        $this->client->markAsRead(42);
        $this->client->sendChatAction(42, ChatAction::UploadPhoto);

        $calls = array_values(array_filter($this->session->calls, static fn (array $call): bool => $call['function'] !== 'inputPeer'));
        self::assertSame(['editMessage', [42, 5, 'y']], [$calls[0]['function'], $calls[0]['arguments']]);
        self::assertSame(['deleteMessages', [42, [5], true]], [$calls[1]['function'], $calls[1]['arguments']]);
        self::assertSame(['forwardMessages', [42, [5], -77, []]], [$calls[2]['function'], $calls[2]['arguments']]);
        $reaction = self::params($calls[3]);
        self::assertSame(['messages.sendReaction', 5, [['_' => 'reactionEmoji', 'emoticon' => '👍']]], [
            $calls[3]['arguments'][0], $reaction['msg_id'] ?? null, $reaction['reaction'] ?? null,
        ]);
        self::assertSame([], self::params($calls[4])['reaction'] ?? null);
        self::assertSame(['markAsRead', [42]], [$calls[5]['function'], $calls[5]['arguments']]);
        self::assertSame(['setTyping', [42, 'sendMessageUploadPhotoAction']], [$calls[6]['function'], $calls[6]['arguments']]);
    }

    public function testMediaTypes(): void
    {
        $document = static fn (array $attributes): array => ['_' => 'messageMediaDocument', 'document' => ['mime_type' => 'x', 'attributes' => $attributes]];

        self::assertNull(MediaType::fromMedia(null));
        self::assertNull(MediaType::fromMedia(['_' => 'messageMediaWebPage']));
        self::assertSame(MediaType::Photo, MediaType::fromMedia(['_' => 'messageMediaPhoto']));
        self::assertSame(MediaType::Voice, MediaType::fromMedia($document([['_' => 'documentAttributeAudio', 'pFlags' => ['voice' => true]]])));
        self::assertSame(MediaType::VideoNote, MediaType::fromMedia($document([['_' => 'documentAttributeVideo', 'pFlags' => ['round_message' => true]]])));
        self::assertSame(MediaType::Animation, MediaType::fromMedia($document([['_' => 'documentAttributeAnimated'], ['_' => 'documentAttributeVideo']])));
        self::assertSame(MediaType::Sticker, MediaType::fromMedia($document([['_' => 'documentAttributeSticker'], ['_' => 'documentAttributeVideo']])));
        self::assertSame(MediaType::Document, MediaType::fromMedia($document([['_' => 'documentAttributeFilename', 'file_name' => 'a.pdf']])));

        $message = Message::fromPayload($this->client, [
            'id' => 1, 'peerId' => 42, 'message' => '', 'date' => 1,
            'media' => $document([['_' => 'documentAttributeFilename', 'file_name' => 'a.pdf']]) + [],
            'reply_to' => ['_' => 'messageReplyHeader', 'reply_to_msg_id' => 0x100000000 + 9],
        ]);
        self::assertSame([true, MediaType::Document, 'a.pdf', 9], [$message->hasMedia, $message->mediaType, $message->fileName, $message->replyToId]);
    }

    public function testMembersOfChannelsAndBasicGroups(): void
    {
        $this->session->results['inputPeer'] = ['_' => 'inputPeerChannel', 'channel_id' => 77, 'access_hash' => '99'];
        $this->session->results['invoke:channels.getParticipants'] = ['users' => [['id' => 1, 'first_name' => 'Ana'], ['id' => 2, 'first_name' => 'Bia']]];

        $members = $this->client->getMembers(-77);

        self::assertSame(['Ana', 'Bia'], array_map(static fn ($user) => $user->firstName, $members));
        self::assertSame(['_' => 'inputChannel', 'channel_id' => 77, 'access_hash' => '99'], self::params($this->lastCall())['channel'] ?? null);

        $this->session->results['inputPeer'] = ['_' => 'inputPeerChat', 'chat_id' => 8];
        $this->session->results['invoke:messages.getFullChat'] = ['users' => [['id' => 3, 'first_name' => 'Caio']]];
        self::assertCount(1, $this->client->getMembers(-8));
        self::assertSame(['chat_id' => 8], self::params($this->lastCall()));
    }

    public function testUsernamesJoinAndLeave(): void
    {
        $this->session->results['resolveUsername'] = -1500;
        $this->session->results['join'] = -1500;

        self::assertSame(-1500, $this->client->resolveUsername('@pam_news'));
        self::assertSame(-1500, $this->client->join('https://t.me/pam_news'));
        $this->client->leave(-1500);
        self::assertSame(['leave', [-1500]], [$this->lastCall()['function'], $this->lastCall()['arguments']]);

        $this->expectException(\InvalidArgumentException::class);
        $this->client->resolveUsername('a b');
    }

    public function testCreateGroupChannelAndInviteLink(): void
    {
        $this->session->results['createChannel'] = -1700;
        $this->session->results['inputPeer'] = ['_' => 'inputPeerChannel', 'channel_id' => 1700, 'access_hash' => '5'];
        $this->session->results['invoke:messages.exportChatInvite'] = ['_' => 'chatInviteExported', 'link' => 'https://t.me/+abc'];

        self::assertSame(-1700, $this->client->createGroup(' Team ', 'about', [42]));
        self::assertSame(['Team', 'about', true, [42]], $this->session->calls[0]['arguments']);
        $this->client->createChannel('News');
        self::assertSame(['News', '', false, []], $this->session->calls[1]['arguments']);
        self::assertSame('https://t.me/+abc', $this->client->inviteLink(-1700));
        $this->client->deleteChat(-1700);
        self::assertSame(['deleteChat', [-1700]], [$this->lastCall()['function'], $this->lastCall()['arguments']]);

        $this->expectException(\InvalidArgumentException::class);
        $this->client->createGroup('  ');
    }

    public function testEditedAndDeletedEvents(): void
    {
        $edited = null;
        $deleted = null;
        $this->client->onMessageEdited(function (MessageEdited $event) use (&$edited): void {
            $edited = $event->message;
        });
        $this->client->onMessagesDeleted(function (MessagesDeleted $event) use (&$deleted): void {
            $deleted = $event;
        });

        $this->session->emit('message_edited', ['message' => ['id' => 4, 'peerId' => 42, 'message' => 'new', 'date' => 1, 'edit_date' => 2]]);
        $this->session->emit('messages_deleted', ['chatId' => -77, 'ids' => [4, 5, 'x']]);

        self::assertSame(['new', 2], [$edited?->text, $edited?->editDate]);
        self::assertSame([-77, [4, 5]], [$deleted?->chatId, $deleted?->messageIds]);
    }

    public function testListenerErrorsGoToOnErrorWhenRegistered(): void
    {
        $this->client->onMessage(static function (): void {
            throw new \RuntimeException('boom');
        });
        $errors = [];
        $this->client->onError(function (ErrorOccurred $event) use (&$errors): void {
            $errors[] = [$event->error->getMessage(), $event->event::class];
        });

        $this->session->emit('message', ['message' => ['id' => 1, 'peerId' => 42, 'message' => 'x', 'date' => 1]]);

        self::assertSame([['boom', MessageReceived::class]], $errors);
    }

    public function testListenerErrorsPropagateWithoutOnError(): void
    {
        $this->client->onMessage(static function (): void {
            throw new \RuntimeException('boom');
        });

        $this->expectExceptionMessage('boom');
        $this->session->emit('message', ['message' => ['id' => 1, 'peerId' => 42, 'message' => 'x', 'date' => 1]]);
    }

    /** @return array{function: string, arguments: list<mixed>} */
    private function lastCall(): array
    {
        $call = end($this->session->calls);
        self::assertIsArray($call);

        return $call;
    }

    /**
     * Second argument of an invoke() call: the MTProto parameters.
     *
     * @param array{function: string, arguments: list<mixed>} $call
     *
     * @return array<mixed>
     */
    private static function params(array $call): array
    {
        $params = $call['arguments'][1] ?? null;

        return is_array($params) ? $params : [];
    }
}
