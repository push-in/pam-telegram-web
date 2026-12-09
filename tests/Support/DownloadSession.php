<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Tests\Support;

use Pam\TelegramWeb\Session;

/**
 * Serves a file of $size bytes through the bridge's download/bufferRead calls, generated
 * a chunk at a time, so a test can download more than the memory_limit without holding it.
 */
final class DownloadSession implements Session
{
    /** @var list<array{function: string, arguments: list<mixed>}> */
    public array $calls = [];

    /** @param 'ok'|'empty'|'oversized' $mode what bufferRead() returns from the second chunk on */
    public function __construct(
        private readonly int $size,
        private readonly string $mode = 'ok',
        private readonly string $name = 'clip.mp4',
        private readonly string $mime = 'video/mp4',
    ) {
    }

    /** The served file's bytes from $offset: byte n is n % 251, so a misplaced chunk shows. */
    public static function bytes(int $offset, int $length): string
    {
        static $pattern = null;
        $pattern ??= implode('', array_map(chr(...), range(0, 250)));

        return substr(str_repeat($pattern, intdiv($length, 251) + 2), $offset % 251, $length);
    }

    public function start(\Closure $onEvent): void
    {
    }

    public function pump(float $timeout): void
    {
    }

    public function call(string $function, #[\SensitiveParameter] array $arguments = [], float $timeout = 30.0): mixed
    {
        $this->calls[] = ['function' => $function, 'arguments' => $arguments];

        return match ($function) {
            'download' => ['name' => $this->name, 'mime' => $this->mime, 'size' => $this->size],
            'bufferRead' => is_int($arguments[1] ?? null) && is_int($arguments[2] ?? null) ? $this->read($arguments[1], $arguments[2]) : null,
            default => null,
        };
    }

    public function close(): void
    {
    }

    private function read(int $offset, int $length): string
    {
        if ($offset > 0 && $this->mode === 'empty') {
            return '';
        }
        $length = min($length, $this->size - $offset);
        if ($offset > 0 && $this->mode === 'oversized') {
            $length += 1;
        }

        return base64_encode(self::bytes($offset, $length));
    }
}
