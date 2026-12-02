<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Support\Payload;

final readonly class User
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public int $id,
        public string $firstName,
        public ?string $lastName,
        public ?string $username,
        public ?string $phone,
        public bool $isBot,
        public array $raw = [],
    ) {
    }

    /** @param array<string, mixed> $user */
    public static function fromPayload(array $user): self
    {
        return new self(
            Payload::id($user, 'id') ?? 0,
            Payload::string($user, 'first_name') ?? '',
            Payload::string($user, 'last_name'),
            Payload::string($user, 'username'),
            Payload::string($user, 'phone'),
            Payload::flag($user, 'bot'),
            $user,
        );
    }

    public function name(): string
    {
        return trim($this->firstName . ' ' . ($this->lastName ?? ''));
    }
}
