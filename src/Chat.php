<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Support\Payload;

final class Chat
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        private readonly Client $client,
        /** Users > 0, groups and channels < 0. */
        public readonly int $id,
        public readonly ChatType $type,
        public readonly string $title,
        public readonly ?string $username,
        public readonly int $unreadCount,
        public readonly bool $pinned,
        public readonly ?Message $lastMessage,
        public readonly array $raw = [],
    ) {
    }

    /**
     * Builds the chat list from a messages.getDialogs result.
     *
     * @param array<string, mixed> $result
     *
     * @return list<self>
     */
    public static function listFromDialogs(Client $client, array $result): array
    {
        $users = [];
        foreach (Payload::objects($result['users'] ?? null) as $user) {
            $users[Payload::id($user, 'id') ?? 0] = $user;
        }
        $chats = [];
        foreach (Payload::objects($result['chats'] ?? null) as $chat) {
            $chats[Payload::id($chat, 'id') ?? 0] = $chat;
        }
        $messages = [];
        foreach (Payload::objects($result['messages'] ?? null) as $message) {
            $peerId = Payload::peerId($message['peer_id'] ?? null);
            $messages[$peerId . ':' . (Payload::id($message, 'id') ?? 0)] = $message;
        }

        $list = [];
        foreach (Payload::objects($result['dialogs'] ?? null) as $dialog) {
            $peerId = Payload::peerId($dialog['peer'] ?? null);
            if ($peerId === null) {
                continue;
            }
            $entity = $peerId > 0 ? ($users[$peerId] ?? []) : ($chats[-$peerId] ?? []);
            $last = $messages[$peerId . ':' . (Payload::id($dialog, 'top_message') ?? 0)] ?? null;
            $list[] = new self(
                $client,
                $peerId,
                self::typeOf($peerId, $entity),
                self::titleOf($peerId, $entity),
                Payload::string($entity, 'username'),
                Payload::id($dialog, 'unread_count') ?? 0,
                Payload::flag($dialog, 'pinned'),
                $last === null ? null : Message::fromPayload($client, $last, $users),
                $dialog,
            );
        }

        return $list;
    }

    /** @param array<string, mixed> $options see Client::sendMessage() */
    public function sendMessage(string $text, array $options = []): ?Message
    {
        return $this->client->sendMessage($this->id, $text, $options);
    }

    /** @param array<string, mixed> $options see Client::sendFile() */
    public function sendFile(string $path, string $caption = '', array $options = []): ?Message
    {
        return $this->client->sendFile($this->id, $path, $caption, $options);
    }

    public function markAsRead(): void
    {
        $this->client->markAsRead($this->id);
    }

    public function sendAction(ChatAction $action = ChatAction::Typing): void
    {
        $this->client->sendChatAction($this->id, $action);
    }

    /** @return list<User> */
    public function members(int $limit = 200): array
    {
        return $this->client->getMembers($this->id, $limit);
    }

    public function leave(): void
    {
        $this->client->leave($this->id);
    }

    /** @return list<Message> */
    public function fetchMessages(int $limit = 50): array
    {
        return $this->client->getMessages($this->id, $limit);
    }

    /** @param array<string, mixed> $entity */
    private static function typeOf(int $peerId, array $entity): ChatType
    {
        if ($peerId > 0) {
            return Payload::flag($entity, 'bot') ? ChatType::Bot : ChatType::Private;
        }
        if (($entity['_'] ?? null) === 'channel' && !Payload::flag($entity, 'megagroup')) {
            return ChatType::Channel;
        }

        return ChatType::Group;
    }

    /** @param array<string, mixed> $entity */
    private static function titleOf(int $peerId, array $entity): string
    {
        if ($peerId > 0) {
            $name = trim((Payload::string($entity, 'first_name') ?? '') . ' ' . (Payload::string($entity, 'last_name') ?? ''));

            return $name !== '' ? $name : (Payload::string($entity, 'username') ?? (string) $peerId);
        }

        return Payload::string($entity, 'title') ?? (string) $peerId;
    }
}
