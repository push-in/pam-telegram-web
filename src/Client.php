<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Event\ErrorOccurred;
use Pam\TelegramWeb\Event\LoggedOut;
use Pam\TelegramWeb\Event\MessageEdited;
use Pam\TelegramWeb\Event\MessageReceived;
use Pam\TelegramWeb\Event\MessagesDeleted;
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
    /** Largest raw chunk: 6 MiB is 8 MiB in base64, well under Chrome DevTools' 16 MiB messages. */
    private const CHUNK_BYTES = 6 * 1024 * 1024;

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

    public function onMessageEdited(callable $listener): self
    {
        return $this->on(MessageEdited::class, $listener);
    }

    public function onMessagesDeleted(callable $listener): self
    {
        return $this->on(MessagesDeleted::class, $listener);
    }

    /** With an error listener, an exception in another listener is reported here instead of ending run(). */
    public function onError(callable $listener): self
    {
        return $this->on(ErrorOccurred::class, $listener);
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
        try {
            $this->session->call('submitPassword', [$password], $this->options->requestTimeoutSeconds);
        } catch (\Throwable $error) {
            // Frames below this one (the browser library's evaluate(), the DevTools command)
            // hold the password as an argument: rethrow without them, keeping only the text.
            throw new TelegramWebException($error->getMessage(), (int) $error->getCode());
        }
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
     * @param array<string, mixed> $options replyTo (message id), silent, noWebpage
     *
     * @return ?Message the sent message, or null if Telegram took more than 15 s to confirm it
     */
    public function sendMessage(int $chatId, string $text, array $options = []): ?Message
    {
        if ($text === '') {
            throw new \InvalidArgumentException('Message text cannot be empty.');
        }

        return $this->sentMessage($this->session->call(
            'sendText',
            [$chatId, $text, $this->sendingOptions($options)],
            $this->options->requestTimeoutSeconds + 15,
        ));
    }

    /**
     * Sends a photo, video or any file. JPEG/PNG/WebP images go as photos and MP4/WebM videos
     * as videos, unless asDocument is set. Waits until the upload is done.
     *
     * @param array<string, mixed> $options replyTo, silent, asDocument, fileName, mimeType
     */
    public function sendFile(int $chatId, string $path, string $caption = '', array $options = []): ?Message
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("File {$path} is not readable.");
        }
        $handle = fopen($path, 'rb') ?: throw new TelegramWebException("Unable to open {$path}.");
        try {
            $key = $this->uploadToPage($handle);
        } finally {
            fclose($handle);
        }
        $name = is_string($options['fileName'] ?? null) ? $options['fileName'] : basename($path);
        $mime = is_string($options['mimeType'] ?? null) ? $options['mimeType'] : self::mimeType($path, $name);

        return $this->sendUploaded($chatId, $key, $name, $mime, $caption, $options);
    }

    /**
     * Same as sendFile(), from bytes in memory.
     *
     * @param array<string, mixed> $options replyTo, silent, asDocument, mimeType
     */
    public function sendFileContents(int $chatId, string $contents, string $fileName, string $caption = '', array $options = []): ?Message
    {
        $handle = fopen('php://temp', 'w+b') ?: throw new TelegramWebException('Unable to buffer the file.');
        try {
            fwrite($handle, $contents);
            rewind($handle);
            $key = $this->uploadToPage($handle);
        } finally {
            fclose($handle);
        }
        $mime = is_string($options['mimeType'] ?? null) ? $options['mimeType'] : self::mimeType(null, $fileName);

        return $this->sendUploaded($chatId, $key, $fileName, $mime, $caption, $options);
    }

    /**
     * Downloads the photo or file of a message (up to ClientOptions::effectiveMaxDownloadBytes())
     * into a temporary file, a chunk at a time: the whole file is never in PHP's memory.
     */
    public function downloadMedia(int $chatId, int $messageId): DownloadedFile
    {
        $maxBytes = $this->options->effectiveMaxDownloadBytes();
        $key = 'download-' . bin2hex(random_bytes(8));
        $file = tmpfile() ?: throw new TelegramWebException('Unable to create a temporary file for the download.');
        try {
            $info = Payload::object($this->session->call(
                'download',
                [$chatId, $messageId, $key, $maxBytes],
                $this->options->fileTimeoutSeconds,
            ));
            $size = Payload::id($info, 'size') ?? 0;
            if ($size < 0) {
                throw new TelegramWebException('The download was corrupted.');
            }
            if ($size > $maxBytes) {
                throw new TelegramWebException("The file has {$size} bytes, more than the {$maxBytes} allowed.");
            }
            $chunkBytes = self::chunkBytes();
            for ($offset = 0; $offset < $size; $offset += strlen($bytes)) {
                $length = min($chunkBytes, $size - $offset);
                $chunk = $this->session->call('bufferRead', [$key, $offset, $length], $this->options->requestTimeoutSeconds);
                $bytes = is_string($chunk) ? base64_decode($chunk, true) : false;
                // An empty chunk would loop forever; a longer one than asked could pass the limit.
                if ($bytes === false || $bytes === '' || strlen($bytes) > $length) {
                    throw new TelegramWebException('The download was corrupted.');
                }
                unset($chunk);
                if (fwrite($file, $bytes) !== strlen($bytes)) {
                    throw new TelegramWebException('Unable to write the download to a temporary file.');
                }
            }
        } catch (\Throwable $error) {
            fclose($file);
            throw $error;
        } finally {
            $this->session->call('bufferDrop', [$key]);
        }

        return new DownloadedFile(
            Payload::string($info, 'name') ?? "file_{$messageId}",
            Payload::string($info, 'mime') ?? 'application/octet-stream',
            $file,
            $size,
            $chatId,
            $messageId,
        );
    }

    /**
     * Raw bytes per bufferRead(): 6 MiB (8 MiB in base64, under Chrome DevTools' 16 MiB
     * messages), less when the memory_limit leaves no room to decode that much at once.
     */
    private static function chunkBytes(): int
    {
        $limit = ClientOptions::memoryLimit();
        if ($limit === null) {
            return self::CHUNK_BYTES;
        }

        // The base64 text, its JSON envelope and the decoded bytes are alive together.
        return max(64 * 1024, min(self::CHUNK_BYTES, intdiv($limit - memory_get_usage(), 16)));
    }

    /** Edits the text (or caption) of one of your messages. */
    public function editMessage(int $chatId, int $messageId, string $text): void
    {
        $this->session->call('editMessage', [$chatId, $messageId, $text], $this->options->requestTimeoutSeconds);
    }

    /**
     * @param list<int> $messageIds
     * @param bool $forEveryone also delete for the other side, when Telegram allows it
     */
    public function deleteMessages(int $chatId, array $messageIds, bool $forEveryone = true): void
    {
        if ($messageIds !== []) {
            $this->session->call('deleteMessages', [$chatId, $messageIds, $forEveryone], $this->options->requestTimeoutSeconds);
        }
    }

    /**
     * @param list<int> $messageIds
     * @param array{dropAuthor?: bool, silent?: bool} $options dropAuthor sends them as copies
     */
    public function forwardMessages(int $fromChatId, array $messageIds, int $toChatId, array $options = []): void
    {
        if ($messageIds !== []) {
            $this->session->call('forwardMessages', [$fromChatId, $messageIds, $toChatId, $options], $this->options->requestTimeoutSeconds);
        }
    }

    /** Sets your reaction to a message, e.g. '👍'; null removes it. */
    public function react(int $chatId, int $messageId, ?string $emoji): void
    {
        $this->invoke('messages.sendReaction', [
            'peer' => $this->inputPeer($chatId),
            'msg_id' => $messageId,
            'reaction' => $emoji === null || $emoji === '' ? [] : [['_' => 'reactionEmoji', 'emoticon' => $emoji]],
        ]);
    }

    /** Marks every message of the chat as read. */
    public function markAsRead(int $chatId): void
    {
        $this->session->call('markAsRead', [$chatId], $this->options->requestTimeoutSeconds);
    }

    /** Shows "typing…" (or another action) to the chat for a few seconds. */
    public function sendChatAction(int $chatId, ChatAction $action = ChatAction::Typing): void
    {
        $this->session->call('setTyping', [$chatId, $action->value], $this->options->requestTimeoutSeconds);
    }

    /**
     * Members of a group, or subscribers of a channel you administer.
     *
     * @return list<User>
     */
    public function getMembers(int $chatId, int $limit = 200): array
    {
        if ($chatId > 0) {
            throw new \InvalidArgumentException('Members exist only in groups and channels.');
        }
        if ($limit < 1 || $limit > 200) {
            throw new \InvalidArgumentException('Member limit must be 1-200.');
        }
        $peer = $this->inputPeer($chatId);
        if (($peer['_'] ?? null) === 'inputPeerChannel') {
            $result = Payload::object($this->invoke('channels.getParticipants', [
                'channel' => ['_' => 'inputChannel', 'channel_id' => $peer['channel_id'] ?? null, 'access_hash' => $peer['access_hash'] ?? null],
                'filter' => ['_' => 'channelParticipantsRecent'],
                'offset' => 0,
                'limit' => $limit,
                'hash' => 0,
            ]));
        } else {
            $result = Payload::object($this->invoke('messages.getFullChat', ['chat_id' => -$chatId]));
        }

        return array_slice(array_map(User::fromPayload(...), Payload::objects($result['users'] ?? null)), 0, $limit);
    }

    /** Peer id of a @username: users > 0, groups and channels < 0. */
    public function resolveUsername(string $username): int
    {
        $username = ltrim(trim($username), '@');
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/D', $username) !== 1) {
            throw new \InvalidArgumentException('Username is invalid.');
        }
        $peerId = $this->session->call('resolveUsername', [$username], $this->options->requestTimeoutSeconds);
        if (!is_int($peerId) || $peerId === 0) {
            throw new TelegramWebException("@{$username} was not found.");
        }

        return $peerId;
    }

    /** Joins a group or channel by @username, t.me link or invite link (t.me/+…). Returns its chat id. */
    public function join(string $usernameOrLink): int
    {
        $chatId = $this->session->call('join', [trim($usernameOrLink)], $this->options->requestTimeoutSeconds);
        if (!is_int($chatId) || $chatId >= 0) {
            throw new TelegramWebException('Unable to join that chat.');
        }

        return $chatId;
    }

    /**
     * Creates a group (a supergroup, so it has history, reactions and invite links) and returns its chat id.
     *
     * @param list<int> $userIds people to add, who must allow being added by you
     */
    public function createGroup(string $title, string $about = '', array $userIds = []): int
    {
        return $this->createChannelOrGroup($title, $about, true, $userIds);
    }

    /** Creates a broadcast channel and returns its chat id. */
    public function createChannel(string $title, string $about = ''): int
    {
        return $this->createChannelOrGroup($title, $about, false, []);
    }

    /** A new invite link for a group or channel you administer. */
    public function inviteLink(int $chatId): string
    {
        $invite = Payload::object($this->invoke('messages.exportChatInvite', ['peer' => $this->inputPeer($chatId)]));

        return Payload::string($invite, 'link') ?? throw new TelegramWebException('Telegram returned no invite link.');
    }

    /** Deletes a group or channel you own, with its whole history, for everyone. This cannot be undone. */
    public function deleteChat(int $chatId): void
    {
        if ($chatId > 0) {
            throw new \InvalidArgumentException('Only groups and channels can be deleted.');
        }
        $this->session->call('deleteChat', [$chatId], $this->options->requestTimeoutSeconds);
    }

    /** Leaves a group or channel. */
    public function leave(int $chatId): void
    {
        if ($chatId > 0) {
            throw new \InvalidArgumentException('Only groups and channels can be left.');
        }
        $this->session->call('leave', [$chatId], $this->options->requestTimeoutSeconds);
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
            case 'message_edited':
                $message = Payload::object($payload['message'] ?? null);
                if ($message !== []) {
                    $this->emit(new MessageEdited(Message::fromPayload(
                        $this,
                        $message,
                        senderName: Payload::string($payload, 'sender'),
                        chatTitle: Payload::string($payload, 'chat'),
                    )));
                }
                break;
            case 'messages_deleted':
                $ids = [];
                foreach (is_array($payload['ids'] ?? null) ? $payload['ids'] : [] as $id) {
                    if (is_int($id) && $id > 0) {
                        $ids[] = $id;
                    }
                }
                $chatId = Payload::id($payload, 'chatId');
                if ($chatId !== null && $ids !== []) {
                    $this->emit(new MessagesDeleted($chatId, $ids));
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

    /** @param list<int> $userIds */
    private function createChannelOrGroup(string $title, string $about, bool $group, array $userIds): int
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 128) {
            throw new \InvalidArgumentException('Title must have 1-128 characters.');
        }
        $chatId = $this->session->call('createChannel', [$title, $about, $group, $userIds], $this->options->requestTimeoutSeconds);
        if (!is_int($chatId) || $chatId >= 0) {
            throw new TelegramWebException('Telegram did not create the chat.');
        }

        return $chatId;
    }

    /** @param resource $handle */
    private function uploadToPage($handle): string
    {
        $key = 'upload-' . bin2hex(random_bytes(8));
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, self::CHUNK_BYTES);
                if ($chunk === false) {
                    throw new TelegramWebException('Unable to read the file.');
                }
                if ($chunk !== '') {
                    $this->session->call('bufferAppend', [$key, base64_encode($chunk)], $this->options->requestTimeoutSeconds);
                }
            }
        } catch (\Throwable $error) {
            $this->session->call('bufferDrop', [$key]);
            throw $error;
        }

        return $key;
    }

    /** @param array<string, mixed> $options */
    private function sendUploaded(int $chatId, string $key, string $name, string $mime, string $caption, array $options): ?Message
    {
        $timeout = $this->options->fileTimeoutSeconds;

        return $this->sentMessage($this->session->call(
            'sendFile',
            [$chatId, $key, $name, $mime, ['caption' => $caption, 'asDocument' => ($options['asDocument'] ?? false) === true] + $this->sendingOptions($options), (int) ($timeout * 1000)],
            $timeout + 5,
        ));
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, int|bool>
     */
    private function sendingOptions(array $options): array
    {
        $result = [];
        if (is_int($options['replyTo'] ?? null)) {
            $result['replyTo'] = $options['replyTo'];
        }
        foreach (['silent', 'noWebpage'] as $flag) {
            if (($options[$flag] ?? false) === true) {
                $result[$flag] = true;
            }
        }

        return $result;
    }

    private function sentMessage(mixed $payload): ?Message
    {
        $message = Payload::object($payload);

        return $message === [] ? null : Message::fromPayload($this, $message);
    }

    private static function mimeType(?string $path, string $name): string
    {
        if ($path !== null && \function_exists('mime_content_type')) {
            $detected = @mime_content_type($path);
            if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
                return $detected;
            }
        }

        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'mp4' => 'video/mp4',
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'mp3' => 'audio/mpeg',
            'ogg', 'oga' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            'pdf' => 'application/pdf',
            'zip' => 'application/zip',
            'txt' => 'text/plain',
            'json' => 'application/json',
            'csv' => 'text/csv',
            default => 'application/octet-stream',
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
            try {
                $listener($event);
            } catch (\Throwable $error) {
                if ($event instanceof ErrorOccurred || ($this->listeners[ErrorOccurred::class] ?? []) === []) {
                    throw $error;
                }
                $this->emit(new ErrorOccurred($error, $event));
            }
        }
    }
}
