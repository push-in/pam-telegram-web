<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Support\Payload;

final class Message
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        private readonly Client $client,
        public readonly int $id,
        /** Chat the message belongs to (users > 0, groups and channels < 0). */
        public readonly int $chatId,
        public readonly ?int $fromId,
        public readonly ?string $fromName,
        public readonly string $text,
        public readonly int $date,
        public readonly bool $outgoing,
        public readonly bool $hasMedia,
        /** Chat name, when known (live events). */
        public readonly ?string $chatTitle = null,
        public readonly array $raw = [],
    ) {
    }

    /**
     * Accepts both raw MTProto messages and Telegram Web's processed messages.
     *
     * @param array<string, mixed> $message
     * @param array<int, array<string, mixed>> $users
     */
    public static function fromPayload(Client $client, array $message, array $users = [], ?string $senderName = null, ?string $chatTitle = null): self
    {
        $chatId = Payload::id($message, 'peerId') ?? Payload::peerId($message['peer_id'] ?? null) ?? 0;
        $fromId = Payload::id($message, 'fromId') ?? Payload::peerId($message['from_id'] ?? null);
        $outgoing = Payload::flag($message, 'out');
        if ($fromId === null && $chatId > 0) {
            $fromId = $outgoing ? null : $chatId;
        }
        $from = $fromId !== null && $fromId > 0 ? ($users[$fromId] ?? null) : null;

        return new self(
            $client,
            Payload::id($message, 'id') ?? Payload::id($message, 'mid') ?? 0,
            $chatId,
            $fromId,
            $senderName ?? ($from === null ? null : User::fromPayload($from)->name()),
            Payload::string($message, 'message') ?? '',
            Payload::id($message, 'date') ?? 0,
            $outgoing,
            is_array($message['media'] ?? null),
            $chatTitle,
            $message,
        );
    }

    /** Sends a message to the same chat. */
    public function reply(string $text): void
    {
        // Telegram Web addresses messages by its local id (mid).
        $mid = Payload::id($this->raw, 'mid') ?? $this->id;
        $this->client->sendMessage($this->chatId, $text, ['replyToMsgId' => $mid]);
    }
}
