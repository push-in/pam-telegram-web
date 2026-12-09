<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

final readonly class ClientOptions
{
    private const DEFAULT_MAX_DOWNLOAD_BYTES = 100 * 1024 * 1024;
    private const FALLBACK_MAX_DOWNLOAD_BYTES = 20 * 1024 * 1024;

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
        /**
         * Largest file downloadMedia() accepts. null = a quarter of PHP's memory_limit (so
         * DownloadedFile::$contents still fits), at most 100 MiB; 100 MiB with no limit.
         */
        public ?int $maxDownloadBytes = null,
    ) {
        if (!str_starts_with($webUrl, 'https://')) {
            throw new \InvalidArgumentException('Telegram Web URL must use https.');
        }
        if ($fileTimeoutSeconds <= 0 || ($maxDownloadBytes !== null && $maxDownloadBytes <= 0)) {
            throw new \InvalidArgumentException('File limits must be positive.');
        }
        if ($requestTimeoutSeconds <= 0) {
            throw new \InvalidArgumentException('Request timeout must be positive.');
        }
    }

    public function effectiveMaxDownloadBytes(): int
    {
        if ($this->maxDownloadBytes !== null) {
            return $this->maxDownloadBytes;
        }
        $setting = trim((string) ini_get('memory_limit'));
        if ($setting === '' || $setting === '-1') {
            return self::DEFAULT_MAX_DOWNLOAD_BYTES;
        }
        $memoryLimit = self::memoryLimit();

        // An unreadable memory_limit gets a conservative budget.
        return $memoryLimit === null
            ? self::FALLBACK_MAX_DOWNLOAD_BYTES
            : max(1, min(self::DEFAULT_MAX_DOWNLOAD_BYTES, intdiv($memoryLimit, 4)));
    }

    /** @internal PHP's memory_limit in bytes; null when there is none or it cannot be read. */
    public static function memoryLimit(): ?int
    {
        $setting = trim((string) ini_get('memory_limit'));
        if ($setting === '' || $setting === '-1') {
            return null;
        }
        $bytes = @ini_parse_quantity($setting);

        return $bytes > 0 ? $bytes : null;
    }

    public function effectiveSessionDirectory(): string
    {
        return $this->sessionDirectory ?? (getcwd() ?: '.') . '/.pam-telegram-web/session';
    }
}
