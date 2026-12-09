<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Tests\Support;

use Pam\TelegramWeb\Session;

/** In-memory Session: tests push bridge events and script call results. */
final class FakeSession implements Session
{
    /** @var list<array{function: string, arguments: list<mixed>}> */
    public array $calls = [];
    /** @var array<string, mixed> results by function name, or by "invoke:<method>" */
    public array $results = [];
    public bool $closed = false;
    private ?\Closure $onEvent = null;

    public function start(\Closure $onEvent): void
    {
        $this->onEvent = $onEvent;
    }

    public function pump(float $timeout): void
    {
    }

    public function call(string $function, #[\SensitiveParameter] array $arguments = [], float $timeout = 30.0): mixed
    {
        $this->calls[] = ['function' => $function, 'arguments' => $arguments];
        $key = $function === 'invoke' && is_string($arguments[0] ?? null) ? 'invoke:' . $arguments[0] : $function;

        return $this->results[$key] ?? null;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    /** @param array<string, mixed> $payload */
    public function emit(string $type, array $payload = []): void
    {
        ($this->onEvent ?? throw new \LogicException('Session not started.'))($type, $payload);
    }
}
