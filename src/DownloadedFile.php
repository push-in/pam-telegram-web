<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

final readonly class DownloadedFile
{
    public function __construct(
        public string $name,
        public string $mimeType,
        public string $contents,
    ) {
    }

    public function size(): int
    {
        return strlen($this->contents);
    }

    /** Saves the file; a directory path keeps the original (sanitized) name. Returns the path. */
    public function saveTo(string $path): string
    {
        if (is_dir($path)) {
            $name = preg_replace('/[^\w.\- ]+/u', '_', basename($this->name)) ?: 'file';
            $path = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . ltrim($name, '.');
        }
        if (file_put_contents($path, $this->contents) !== strlen($this->contents)) {
            throw new Exception\TelegramWebException("Unable to write {$path}.");
        }

        return $path;
    }
}
