<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Event\LoggedOut;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\PasswordRequired;
use Pam\TelegramWeb\Event\QrCodeReceived;
use Pam\TelegramWeb\Event\Ready;
use Pam\TelegramWeb\Exception\TelegramWebException;
use Pam\TelegramWeb\Support\Payload;

/**
 * A logged-in Telegram account, through Telegram Web.
 *
 *     $client = new Client();
 *     $client->onQrCode(fn ($e) => print $e->terminal());
 *     $client->onReady(fn ($e) => print "Logged in as {$e->me?->name()}\n");
 *     $client->onMessage(fn ($e) => $e->message->text === 'ping' && $e->message->reply('pong'));
 *     $client->run();
 */
final class Client
{
    /** @var array<string, list<\Closure>> */
    private array $listeners = [];
    private readonly Session $session;
    private bool $started = false;
    private bool $running = false;
    private bool $ready = false;
    private ?User $me = null;

    public function __construct(
        private readonly ClientOptions $options = new ClientOptions(),
        ?Session $session = null,
    ) {
        $this->session = $session ?? new BrowserSession($options);
    }

    public function onQrCode(callable $listener): self
    {
        return $this->on(QrCodeReceived::class, $listener);
    }

    public function onPasswordRequired(callable $listener): self
    {
        return $this->on(PasswordRequired::class, $listener);
    }

    public function onReady(callable $listener): self
    {
        return $this->on(Ready::class, $listener);
    }

    public function onMessage(callable $listener): self
    {
        return $this->on(MessageReceived::class, $listener);
    }

    public function onLoggedOut(callable $listener): self
    {
        return $this->on(LoggedOut::class, $listener);
    }

    /** Opens Telegram Web. Called by run(); call it yourself to drive pump(). */
    public function initialize(): void
    {
        if ($this->started) {
            return;
        }
        $this->started = true;
        $this->session->start($this->handleEvent(...));
    }

    /** Delivers events for up to $timeout seconds. */
    public function pump(float $timeout = 1.0): void
    {
        $this->initialize();
        $this->session->pump($timeout);
    }

    /**
     * Runs until stop(), a logout or $shouldStop() returns true.
     *
     * @param ?\Closure(): bool $shouldStop
     */
    public function run(?\Closure $shouldStop = null): void
    {
        $this->initialize();
        $this->running = true;
        $restoreSignals = $this->trapSignals();
        try {
            while ($this->running && !($shouldStop !== null && $shouldStop())) {
                $this->session->pump(1.0);
            }
        } finally {
            $this->running = false;
            $restoreSignals();
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    /** Waits until the account is logged in (after the QR scan). */
    public function waitUntilReady(float $timeout = 120.0): void
    {
        $this->initialize();
        $deadline = microtime(true) + $timeout;
        while (!$this->ready) {
            if (microtime(true) >= $deadline) {
                throw new TelegramWebException('Timed out waiting for Telegram Web login.');
            }
            $this->session->pump(0.5);
        }
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    public function submitPassword(#[\SensitiveParameter] string $password): void
    {
        $this->session->call('submitPassword', [$password], $this->options->requestTimeoutSeconds);
    }

    public function getMe(): User
    {
        if ($this->me === null) {
            $users = Payload::objects($this->invoke('users.getUsers', ['id' => [['_' => 'inputUserSelf']]]));
            $this->me = User::fromPayload($users[0] ?? throw new TelegramWebException('Not logged in.'));
        }

        return $this->me;
    }

    /** @return list<Chat> Most recent first. */
    public function getChats(int $limit = 50): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Chat limit must be 1-100.');
        }
        $result = $this->invoke('messages.getDialogs', [
            'offset_date' => 0,
            'offset_id' => 0,
            'offset_peer' => ['_' => 'inputPeerEmpty'],
            'limit' => $limit,
            'hash' => 0,
        ]);

        return Chat::listFromDialogs($this, Payload::object($result));
    }

    /** @return list<Message> Newest first. */
    public function getMessages(int $chatId, int $limit = 50): array
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Message limit must be 1-100.');
        }
        $result = Payload::object($this->invoke('messages.getHistory', [
            'peer' => $this->inputPeer($chatId),
            'offset_id' => 0,
            'offset_date' => 0,
            'add_offset' => 0,
            'limit' => $limit,
            'max_id' => 0,
            'min_id' => 0,
            'hash' => 0,
        ]));
        $users = [];
        foreach (Payload::objects($result['users'] ?? null) as $user) {
            $users[Payload::id($user, 'id') ?? 0] = $user;
        }

        return array_map(
            fn (array $message): Message => Message::fromPayload($this, $message, $users),
            Payload::objects($result['messages'] ?? null),
        );
    }

    /**
     * Sends a text message through Telegram Web (it appears in your other devices too).
     *
     * @param array<string, mixed> $options Telegram Web sendText options, e.g. replyToMsgId
     */
    public function sendMessage(int $chatId, string $text, array $options = []): void
    {
        if ($text === '') {
            throw new \InvalidArgumentException('Message text cannot be empty.');
        }
        $this->session->call('sendText', [$chatId, $text, $options], $this->options->requestTimeoutSeconds);
    }

    /**
     * Calls any MTProto API method (https://core.telegram.org/methods) with this account.
     * Pass bytes as ['$bytes' => base64] and int64 values as ['$long' => '123'].
     *
     * @param array<string, mixed> $params
     */
    public function invoke(string $method, array $params = []): mixed
    {
        if (preg_match('/^[a-z][A-Za-z0-9]*(\.[a-z][A-Za-z0-9]*)?$/D', $method) !== 1) {
            throw new \InvalidArgumentException('MTProto method name is invalid.');
        }

        return $this->session->call('invoke', [$method, $params], $this->options->requestTimeoutSeconds);
    }

    /** @return array<string, mixed> InputPeer for a chat id the account knows. */
    public function inputPeer(int $chatId): array
    {
        $peer = Payload::object($this->session->call('inputPeer', [$chatId], $this->options->requestTimeoutSeconds));
        if (($peer['_'] ?? 'inputPeerEmpty') === 'inputPeerEmpty') {
            throw new TelegramWebException("Unknown chat {$chatId}: load it with getChats() first.");
        }

        return $peer;
    }

    /** Ends this Telegram session (it disappears from Settings > Devices). */
    public function logout(): void
    {
        $this->session->call('logout', [], $this->options->requestTimeoutSeconds);
        $this->ready = false;
        $this->me = null;
    }

    /** Closes the browser; the login stays saved in the session directory. */
    public function close(): void
    {
        $this->running = false;
        $this->session->close();
        $this->started = false;
    }

    /** @param array<string, mixed> $payload */
    private function handleEvent(string $type, array $payload): void
    {
        switch ($type) {
            case 'qr':
                $png = base64_decode(Payload::string($payload, 'png') ?? '', true);
                if ($png !== false && $png !== '') {
                    $this->emit(new QrCodeReceived(QrCode::decode($png)));
                }
                break;
            case 'password_required':
                $this->emit(new PasswordRequired());
                break;
            case 'ready':
                $me = Payload::object($payload['me'] ?? null);
                $this->me = $me === [] ? null : User::fromPayload($me);
                $this->ready = true;
                $this->emit(new Ready($this->me));
                break;
            case 'message':
                $message = Payload::object($payload['message'] ?? null);
                if ($message !== []) {
                    $this->emit(new MessageReceived(Message::fromPayload(
                        $this,
                        $message,
                        senderName: Payload::string($payload, 'sender'),
                        chatTitle: Payload::string($payload, 'chat'),
                    )));
                }
                break;
            case 'logout':
                $this->ready = false;
                $this->me = null;
                $this->emit(new LoggedOut());
                break;
        }
    }

    /**
     * Ctrl+C / SIGTERM end run() instead of killing PHP, so the caller can close()
     * the browser instead of leaving Chromium orphaned.
     *
     * @return \Closure(): void
     */
    private function trapSignals(): \Closure
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_async_signals')) {
            return static function (): void {
            };
        }
        $async = pcntl_async_signals(true);
        $previous = [SIGINT => pcntl_signal_get_handler(SIGINT), SIGTERM => pcntl_signal_get_handler(SIGTERM)];
        $stop = function (): void {
            $this->stop();
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);

        return static function () use ($previous, $async): void {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($async);
        };
    }

    private function on(string $event, callable $listener): self
    {
        $this->listeners[$event][] = \Closure::fromCallable($listener);

        return $this;
    }

    private function emit(object $event): void
    {
        foreach ($this->listeners[$event::class] ?? [] as $listener) {
            $listener($event);
        }
    }
}
