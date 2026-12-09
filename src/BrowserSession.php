<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\Browser\Browser;
use Pam\Browser\Chromium\ExecutableLocator;
use Pam\Browser\Chromium\LaunchOptions;
use Pam\Browser\Exception\ProtocolException;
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

        $executable = ExecutableLocator::discover($this->options->browserExecutable);
        $this->browser = Browser::launch(new LaunchOptions(
            $executable,
            $directory,
            $this->options->headless,
            $this->options->browserTimeoutSeconds,
            [
                '--disable-dev-shm-usage',
                '--window-size=1280,800',
                // No work while nobody looks at the page, but keep timers alive for the bridge.
                '--disable-background-timer-throttling',
                '--disable-renderer-backgrounding',
                ...$this->userAgentArgument($executable),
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

    public function call(string $function, #[\SensitiveParameter] array $arguments = [], float $timeout = 30.0): mixed
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $function) !== 1) {
            throw new \InvalidArgumentException('Bridge function name is invalid.');
        }
        $page = $this->page();
        $deadline = microtime(true) + $timeout;
        $page->waitForFunction('!!(globalThis.PamTelegram && globalThis.PamTelegram.startJob)', $timeout, 0.1);
        $encoded = json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            $job = $page->evaluate("globalThis.PamTelegram.startJob('{$function}', {$encoded})");
            if (!is_int($job)) {
                throw new TelegramWebException("Unable to start {$function}().");
            }
            while (true) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0) {
                    $page->evaluate("globalThis.PamTelegram.jobCancel({$job})");
                    throw new TelegramWebException(sprintf('Telegram Web did not finish %s() in %.0f s.', $function, $timeout));
                }
                // Each poll stays far below the 30 s DevTools limit.
                $waitMs = (int) max(50, min(10_000, $remaining * 1000));
                $result = $page->evaluate("(async () => JSON.stringify(await globalThis.PamTelegram.jobWait({$job}, {$waitMs})))()");
                $state = is_string($result) ? json_decode($result, true, 512, JSON_THROW_ON_ERROR) : null;
                if (is_array($state) && ($state['done'] ?? false) === true) {
                    return $state['value'] ?? null;
                }
            }
        } catch (ProtocolException $error) {
            // Keep Telegram's error text, not the JavaScript stack under it.
            $message = preg_replace('/^JavaScript evaluation failed: (Error: )?/', '', $error->getMessage()) ?? $error->getMessage();
            $message = strtok($message, "\n") ?: $message;
            $message = preg_replace('/^CODE#\d+ /', '', $message) ?? $message;
            throw new TelegramWebException($message, 0, $error);
        }
    }

    public function close(): void
    {
        $this->page = null;
        $this->browser?->close();
        $this->browser = null;
    }

    /**
     * Headless Chrome announces itself as "HeadlessChrome" in the page, in workers and on the
     * wire; Telegram may end such sessions as automation. Use the regular desktop user agent.
     *
     * @return list<string>
     */
    private function userAgentArgument(string $executable): array
    {
        if (!$this->options->headless || $this->options->userAgent === false) {
            return [];
        }
        if (is_string($this->options->userAgent)) {
            return ['--user-agent=' . $this->options->userAgent];
        }
        $version = @shell_exec(escapeshellarg($executable) . ' --version 2>/dev/null');
        if (!is_string($version) || preg_match('/(\d+)\.\d+\.\d+\.\d+/', $version, $match) !== 1) {
            return [];
        }
        $platform = match (PHP_OS_FAMILY) {
            'Darwin' => 'Macintosh; Intel Mac OS X 10_15_7',
            'Windows' => 'Windows NT 10.0; Win64; x64',
            default => 'X11; Linux x86_64',
        };

        return ["--user-agent=Mozilla/5.0 ({$platform}) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/{$match[1]}.0.0.0 Safari/537.36"];
    }

    private function page(): Page
    {
        return $this->page ?? throw new TelegramWebException('The session is not started.');
    }
}
