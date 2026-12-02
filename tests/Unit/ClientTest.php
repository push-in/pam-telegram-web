<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Tests\Unit;

use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode as Generator;
use chillerlan\QRCode\QROptions;
use Pam\TelegramWeb\ChatType;
use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\Event\LoggedOut;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\PasswordRequired;
use Pam\TelegramWeb\Event\QrCodeReceived;
use Pam\TelegramWeb\Event\Ready;
use Pam\TelegramWeb\Exception\TelegramWebException;
use Pam\TelegramWeb\QrCode;
use Pam\TelegramWeb\Tests\Support\FakeSession;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    private FakeSession $session;
    private Client $client;

    protected function setUp(): void
    {
        $this->session = new FakeSession();
        $this->client = new Client(session: $this->session);
        $this->client->initialize();
    }

    public function testQrEventIsDecodedFromThePagePng(): void
    {
        $links = [];
        $this->client->onQrCode(function (QrCodeReceived $event) use (&$links): void {
            $links[] = $event->link;
        });

        $this->session->emit('qr', ['png' => base64_encode(self::png('tg://login?token=AQIDBAUG'))]);

        self::assertSame(['tg://login?token=AQIDBAUG'], $links);
        self::assertStringContainsString('█', (new QrCodeReceived($links[0]))->terminal());
    }

    public function testQrThatIsNotALoginLinkIsRejected(): void
    {
        $this->expectException(TelegramWebException::class);
        QrCode::decode(self::png('https://example.com'));
    }

    public function testReadyCarriesTheAccount(): void
    {
        $seen = null;
        $this->client->onReady(function (Ready $event) use (&$seen): void {
            $seen = $event->me?->name();
        });

        $this->session->emit('ready', ['id' => 7, 'me' => ['_' => 'user', 'id' => 7, 'first_name' => 'Alice', 'last_name' => 'Doe', 'pFlags' => ['self' => true]]]);

        self::assertSame('Alice Doe', $seen);
        self::assertTrue($this->client->isReady());
        self::assertSame(7, $this->client->getMe()->id);
        self::assertSame([], $this->session->calls, 'getMe() uses the account from the ready event');
    }

    public function testPasswordAndLogoutEvents(): void
    {
        $events = [];
        $this->client->onPasswordRequired(function (PasswordRequired $event) use (&$events): void {
            $events[] = 'password';
        });
        $this->client->onLoggedOut(function (LoggedOut $event) use (&$events): void {
            $events[] = 'logout';
        });

        $this->session->emit('password_required');
        $this->client->submitPassword('secret');
        $this->session->emit('logout');

        self::assertSame(['password', 'logout'], $events);
        self::assertSame(['submitPassword', ['secret']], [$this->session->calls[0]['function'], $this->session->calls[0]['arguments']]);
        self::assertFalse($this->client->isReady());
    }

    public function testIncomingMessageFromTelegramWeb(): void
    {
        $received = null;
        $this->client->onMessage(function (MessageReceived $event) use (&$received): void {
            $received = $event->message;
        });

        $this->session->emit('message', ['message' => [
            '_' => 'message', 'mid' => 55, 'id' => 55, 'peerId' => 42, 'fromId' => 42,
            'message' => 'ping', 'date' => 1_700_000_000, 'pFlags' => [],
        ], 'sender' => 'Bob', 'chat' => 'Bob']);

        self::assertNotNull($received);
        self::assertSame([55, 42, 42, 'ping', false, 'Bob', 'Bob'], [$received->id, $received->chatId, $received->fromId, $received->text, $received->outgoing, $received->fromName, $received->chatTitle]);

        $received->reply('pong');
        self::assertSame('sendText', $this->session->calls[0]['function']);
        self::assertSame([42, 'pong', ['replyToMsgId' => 55]], $this->session->calls[0]['arguments']);
    }

    public function testGetChatsMapsDialogs(): void
    {
        $this->session->results['invoke:messages.getDialogs'] = [
            '_' => 'messages.dialogsSlice',
            'dialogs' => [
                ['_' => 'dialog', 'peer' => ['_' => 'peerUser', 'user_id' => 42], 'top_message' => 9, 'unread_count' => 2, 'pFlags' => ['pinned' => true]],
                ['_' => 'dialog', 'peer' => ['_' => 'peerChannel', 'channel_id' => '1234567890'], 'top_message' => 3, 'unread_count' => 0, 'pFlags' => []],
                ['_' => 'dialog', 'peer' => ['_' => 'peerChannel', 'channel_id' => 77], 'top_message' => 1, 'unread_count' => 5, 'pFlags' => []],
                ['_' => 'dialog', 'peer' => ['_' => 'peerUser', 'user_id' => 8], 'top_message' => 0, 'unread_count' => 0, 'pFlags' => []],
            ],
            'messages' => [
                ['_' => 'message', 'id' => 9, 'peer_id' => ['_' => 'peerUser', 'user_id' => 42], 'message' => 'hello', 'date' => 1, 'pFlags' => []],
                ['_' => 'message', 'id' => 3, 'peer_id' => ['_' => 'peerChannel', 'channel_id' => '1234567890'], 'from_id' => ['_' => 'peerUser', 'user_id' => 42], 'message' => 'hi group', 'date' => 2, 'pFlags' => []],
            ],
            'users' => [
                ['_' => 'user', 'id' => 42, 'first_name' => 'Bob', 'username' => 'bob', 'pFlags' => []],
                ['_' => 'user', 'id' => 8, 'first_name' => 'Helper', 'pFlags' => ['bot' => true]],
            ],
            'chats' => [
                ['_' => 'channel', 'id' => '1234567890', 'title' => 'Team', 'pFlags' => ['megagroup' => true]],
                ['_' => 'channel', 'id' => 77, 'title' => 'News', 'username' => 'news', 'pFlags' => ['broadcast' => true]],
            ],
        ];

        $chats = $this->client->getChats(10);

        self::assertSame(
            [[42, 'private', 'Bob', 2, true], [-1234567890, 'group', 'Team', 0, false], [-77, 'channel', 'News', 5, false], [8, 'bot', 'Helper', 0, false]],
            array_map(static fn ($c) => [$c->id, $c->type->value, $c->title, $c->unreadCount, $c->pinned], $chats),
        );
        self::assertSame('hello', $chats[0]->lastMessage?->text);
        self::assertSame('Bob', $chats[1]->lastMessage?->fromName);
        self::assertSame(ChatType::Channel, $chats[2]->type);
        self::assertSame(['messages.getDialogs', ['offset_date' => 0, 'offset_id' => 0, 'offset_peer' => ['_' => 'inputPeerEmpty'], 'limit' => 10, 'hash' => 0]], $this->session->calls[0]['arguments']);
    }

    public function testGetMessagesUsesTheChatInputPeer(): void
    {
        $peer = ['_' => 'inputPeerUser', 'user_id' => 42, 'access_hash' => '99'];
        $this->session->results['inputPeer'] = $peer;
        $this->session->results['invoke:messages.getHistory'] = [
            '_' => 'messages.messages',
            'messages' => [
                ['_' => 'message', 'id' => 2, 'peer_id' => ['_' => 'peerUser', 'user_id' => 42], 'message' => 'two', 'date' => 2, 'pFlags' => ['out' => true]],
                ['_' => 'message', 'id' => 1, 'peer_id' => ['_' => 'peerUser', 'user_id' => 42], 'message' => 'one', 'date' => 1, 'pFlags' => [], 'media' => ['_' => 'messageMediaPhoto']],
            ],
            'users' => [['_' => 'user', 'id' => 42, 'first_name' => 'Bob', 'pFlags' => []]],
        ];

        $messages = $this->client->getMessages(42, 2);

        self::assertSame([[2, 'two', true, null, false], [1, 'one', false, 'Bob', true]], array_map(
            static fn ($m) => [$m->id, $m->text, $m->outgoing, $m->fromName, $m->hasMedia],
            $messages,
        ));
        $params = $this->session->calls[1]['arguments'][1] ?? null;
        self::assertIsArray($params);
        self::assertSame($peer, $params['peer'] ?? null);
    }

    public function testUnknownChatAndInvalidInputAreRejected(): void
    {
        $this->session->results['inputPeer'] = ['_' => 'inputPeerEmpty'];
        try {
            $this->client->getMessages(5);
            self::fail('Expected an unknown chat error.');
        } catch (TelegramWebException $error) {
            self::assertStringContainsString('Unknown chat 5', $error->getMessage());
        }
        try {
            $this->client->invoke('bad method');
            self::fail('Expected an invalid method error.');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $this->client->sendMessage(1, '');
    }

    public function testCloseClosesTheSession(): void
    {
        $this->client->close();
        self::assertTrue($this->session->closed);
    }

    private static function png(string $data): string
    {
        $png = (new Generator(new QROptions(['outputInterface' => QRGdImagePNG::class, 'outputBase64' => false, 'scale' => 6])))->render($data);

        return is_string($png) ? $png : '';
    }
}
