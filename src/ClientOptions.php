<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

final readonly class ClientOptions
{
    /**
     * @param ?string $sessionDirectory Chrome profile that holds the logged-in session.
     *                                  Treat it like a password. Default: ./.pam-telegram-web/session
     * @param list<string> $browserArguments extra Chromium flags
     */
    public function __construct(
        public ?string $sessionDirectory = null,
        public ?string $browserExecutable = null,
        public bool $headless = true,
        public float $browserTimeoutSeconds = 30.0,
        public array $browserArguments = [],
        public string $webUrl = 'https://web.telegram.org/k/',
        public float $requestTimeoutSeconds = 30.0,
        /** null = desktop Chrome user agent in headless mode, false = Chrome's own, string = custom */
        public string|false|null $userAgent = null,
        /** Upload/download time limit for one file. */
        public float $fileTimeoutSeconds = 300.0,
        /** Largest file downloadMedia() accepts. */
        public int $maxDownloadBytes = 100 * 1024 * 1024,
    ) {
        if (!str_starts_with($webUrl, 'https://')) {
            throw new \InvalidArgumentException('Telegram Web URL must use https.');
        }
        if ($fileTimeoutSeconds <= 0 || $maxDownloadBytes <= 0) {
            throw new \InvalidArgumentException('File limits must be positive.');
        }
        if ($requestTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('Request timeout must be positive.');
        }
    }

    public function effectiveSessionDirectory(): string
    {
        return $this->sessionDirectory ?? (getcwd() ?: '.') . '/.pam-telegram-web/session';
    }
}
