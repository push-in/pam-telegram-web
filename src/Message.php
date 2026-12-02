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
        public readonly ?MediaType $mediaType = null,
        public readonly ?string $fileName = null,
        public readonly ?string $mimeType = null,
        public readonly ?int $fileSize = null,
        public readonly ?int $replyToId = null,
        public readonly ?int $editDate = null,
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

        $mediaType = MediaType::fromMedia($message['media'] ?? null);
        $document = Payload::object(Payload::object($message['media'] ?? null)['document'] ?? null);
        $fileName = null;
        foreach (Payload::objects($document['attributes'] ?? null) as $attribute) {
            if (($attribute['_'] ?? null) === 'documentAttributeFilename') {
                $fileName = Payload::string($attribute, 'file_name');
            }
        }
        $replyTo = Payload::object($message['reply_to'] ?? null);

        return new self(
            $client,
            self::serverId(Payload::id($message, 'id') ?? Payload::id($message, 'mid') ?? 0),
            $chatId,
            $fromId,
            $senderName ?? ($from === null ? null : User::fromPayload($from)->name()),
            Payload::string($message, 'message') ?? '',
            Payload::id($message, 'date') ?? 0,
            $outgoing,
            $mediaType !== null,
            $chatTitle,
            $message,
            $mediaType,
            $fileName,
            $mediaType === MediaType::Photo ? 'image/jpeg' : Payload::string($document, 'mime_type'),
            Payload::id($document, 'size'),
            ($replyToId = Payload::id($replyTo, 'reply_to_msg_id')) === null ? null : self::serverId($replyToId),
            Payload::id($message, 'edit_date'),
        );
    }

    /** Telegram Web keys channel messages by a local id (2^32 + the server id); PHP always uses the server id. */
    private static function serverId(int $id): int
    {
        return $id >= 0x100000000 ? $id % 0x100000000 : $id;
    }

    /**
     * Replies to this message in the same chat.
     *
     * @param array<string, mixed> $options see Client::sendMessage()
     */
    public function reply(string $text, array $options = []): ?self
    {
        return $this->client->sendMessage($this->chatId, $text, ['replyTo' => $this->id] + $options);
    }

    /**
     * Replies with a photo, video or file.
     *
     * @param array<string, mixed> $options see Client::sendFile()
     */
    public function replyWithFile(string $path, string $caption = '', array $options = []): ?self
    {
        return $this->client->sendFile($this->chatId, $path, $caption, ['replyTo' => $this->id] + $options);
    }

    public function edit(string $text): void
    {
        $this->client->editMessage($this->chatId, $this->id, $text);
    }

    /** Deletes the message, for everyone by default (when Telegram allows it). */
    public function delete(bool $forEveryone = true): void
    {
        $this->client->deleteMessages($this->chatId, [$this->id], $forEveryone);
    }

    public function forwardTo(int $chatId): void
    {
        $this->client->forwardMessages($this->chatId, [$this->id], $chatId);
    }

    /** Sets your reaction, e.g. '👍'; null removes it. */
    public function react(?string $emoji): void
    {
        $this->client->react($this->chatId, $this->id, $emoji);
    }

    /** Downloads the photo or file of this message. */
    public function download(): DownloadedFile
    {
        return $this->client->downloadMedia($this->chatId, $this->id);
    }
}
