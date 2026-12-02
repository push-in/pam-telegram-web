<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Support;

/** @internal Typed reads from decoded Telegram objects. */
final class Payload
{
    /** @return array<string, mixed> */
    public static function object(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<array<string, mixed>> */
    public static function objects(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $result = [];
        foreach ($value as $item) {
            if (is_array($item)) {
                /** @var array<string, mixed> $item */
                $result[] = $item;
            }
        }

        return $result;
    }

    /** @param array<string, mixed> $object */
    public static function string(array $object, string $key): ?string
    {
        $value = $object[$key] ?? null;

        return is_string($value) ? $value : (is_int($value) ? (string) $value : null);
    }

    /**
     * Telegram ids may arrive as int or as a decimal string (int64).
     *
     * @param array<string, mixed> $object
     */
    public static function id(array $object, string $key): ?int
    {
        $value = $object[$key] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,19}$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Boolean flags live in `pFlags` in Telegram Web objects.
     *
     * @param array<string, mixed> $object
     */
    public static function flag(array $object, string $name): bool
    {
        $flags = $object['pFlags'] ?? null;

        return (is_array($flags) && ($flags[$name] ?? false) === true) || ($object[$name] ?? false) === true;
    }

    /** Peer id as used by Telegram Web: users > 0, groups and channels < 0. */
    public static function peerId(mixed $peer): ?int
    {
        $peer = self::object($peer);

        return match ($peer['_'] ?? null) {
            'peerUser' => self::id($peer, 'user_id'),
            'peerChat' => ($id = self::id($peer, 'chat_id')) === null ? null : -$id,
            'peerChannel' => ($id = self::id($peer, 'channel_id')) === null ? null : -$id,
            default => null,
        };
    }
}
