<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\Browser\Browser;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Page;
use Pam\TelegramWeb\Exception\TelegramWebException;

/** Telegram Web running in headless Chromium, driven over the DevTools Protocol. */
final class BrowserSession implements Session
{
    private const BINDING = 'pamTelegramBridge';

    private ?Browser $browser = null;
    private ?Page $page = null;

    public function __construct(private readonly ClientOptions $options = new ClientOptions())
    {
    }

    public function start(\Closure $onEvent): void
    {
        $directory = $this->options->effectiveSessionDirectory();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new TelegramWebException('Unable to create the session directory.');
        }
        @chmod($directory, 0700);

        $this->browser = Browser::launch(new LaunchOptions(
            $this->options->browserExecutable,
            $directory,
            $this->options->headless,
            $this->options->browserTimeoutSeconds,
            [
                '--disable-dev-shm-usage',
                '--window-size=1280,800',
                // No work while nobody looks at the page, but keep timers alive for the bridge.
                '--disable-background-timer-throttling',
                '--disable-renderer-backgrounding',
                ...$this->options->browserArguments,
            ],
        ));
        $page = $this->browser->newPage();
        $page->enable();
        $page->exposeBinding(self::BINDING, static function (mixed $message) use ($onEvent): void {
            if (!is_array($message) || !is_string($message['type'] ?? null)) {
                return;
            }
            $payload = is_array($message['payload'] ?? null) ? $message['payload'] : [];

            /** @var array<string, mixed> $payload */
            $onEvent($message['type'], $payload);
        });
        $page->addScriptOnNewDocument(Bridge::source());
        $page->navigate($this->options->webUrl, $this->options->browserTimeoutSeconds);
        $this->page = $page;
    }

    public function pump(float $timeout): void
    {
        $this->page()->pump($timeout);
    }

    public function call(string $function, array $arguments = [], float $timeout = 30.0): mixed
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $function) !== 1) {
            throw new \InvalidArgumentException('Bridge function name is invalid.');
        }
        $page = $this->page();
        $page->waitForFunction('!!globalThis.PamTelegram', $timeout, 0.1);
        $encoded = json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $result = $page->evaluate(
            "(async () => JSON.stringify(await globalThis.PamTelegram.{$function}(...{$encoded})))()",
        );
        if (!is_string($result)) {
            return null;
        }

        return json_decode($result, true, 512, JSON_THROW_ON_ERROR);
    }

    public function close(): void
    {
        $this->page = null;
        $this->browser?->close();
        $this->browser = null;
    }

    private function page(): Page
    {
        return $this->page ?? throw new TelegramWebException('The session is not started.');
    }
}
