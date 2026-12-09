<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

/**
 * The connection to one Telegram Web page. BrowserSession is the real one;
 * tests use a fake.
 */
interface Session
{
    /**
     * Opens Telegram Web and starts delivering bridge events.
     *
     * @param \Closure(string, array<string, mixed>): void $onEvent
     */
    public function start(\Closure $onEvent): void;

    /** Delivers pending events, waiting up to $timeout seconds for one. */
    public function pump(float $timeout): void;

    /**
     * Calls PamTelegram.<function>(...$arguments) in the page and returns its JSON result.
     *
     * @param list<mixed> $arguments
     */
    public function call(string $function, #[\SensitiveParameter] array $arguments = [], float $timeout = 30.0): mixed;

    public function close(): void;
}
