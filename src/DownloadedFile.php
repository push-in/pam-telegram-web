<?php

declare(strict_types=1);

namespace Pam\TelegramWeb;

use Pam\TelegramWeb\Exception\TelegramWebException;

/**
 * A downloaded photo or file, kept in a temporary file (deleted with this object), never
 * whole in memory: saveTo() and saveAs() copy it in blocks. Only $contents reads it all.
 */
final class DownloadedFile
{
    /** Extensions saveTo() gives a generated name, by MIME type; anything else is .bin. */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'application/pdf' => 'pdf',
        'application/zip' => 'zip',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/x-tgsticker' => 'tgs',
    ];

    /** The whole file, read on each access: mind the memory_limit for large files. */
    public string $contents {
        get {
            $this->rewind();
            $contents = stream_get_contents($this->file);
            if ($contents === false || strlen($contents) !== $this->bytes) {
                throw new TelegramWebException('Unable to read the downloaded file.');
            }

            return $contents;
        }
    }

    /**
     * @param string $name the file name the sender chose: their data, not a safe path
     * @param resource $file a readable temporary file holding exactly $bytes bytes
     */
    public function __construct(
        public readonly string $name,
        public readonly string $mimeType,
        private $file,
        private readonly int $bytes,
        private readonly int $chatId = 0,
        private readonly int $messageId = 0,
    ) {
        if (!is_resource($file) || $bytes < 0) {
            throw new \InvalidArgumentException('A downloaded file needs an open stream and its size.');
        }
    }

    public function __destruct()
    {
        if (is_resource($this->file)) {
            fclose($this->file);
        }
    }

    public function size(): int
    {
        return $this->bytes;
    }

    /**
     * Saves the file into an existing directory, under a name of its own: the chat, the
     * message, random bytes and an extension chosen from the MIME type, never one the sender
     * sent (`shell.php`, `index.html`). With $keepSenderName the sanitized sender's name is
     * used instead. Either way an existing file or symlink is never replaced. Returns the path.
     */
    public function saveTo(string $directory, bool $keepSenderName = false): string
    {
        if (!is_dir($directory)) {
            throw new TelegramWebException("{$directory} is not a directory: create it, or name the file with saveAs().");
        }
        $name = $keepSenderName
            ? ltrim(preg_replace('/[^\w.\- ]+/u', '_', basename($this->name)) ?? '', '.')
            : sprintf('%d_%d_%s.%s', $this->chatId, $this->messageId, bin2hex(random_bytes(6)), self::EXTENSIONS[strtolower($this->mimeType)] ?? 'bin');

        return $this->saveAs(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . ($name !== '' ? $name : 'file.bin'));
    }

    /**
     * Saves the file at $path, which must not exist yet: an existing file or symlink there,
     * even a dangling one, is never replaced nor followed. Returns $path.
     */
    public function saveAs(string $path): string
    {
        // fopen($path, 'x') is not enough: PHP resolves a dangling symlink before open(2), and
        // creates its target. So write a file of our own next to $path, then link() it there:
        // link() fails on any existing entry and never follows a symlink.
        $partial = dirname($path) . DIRECTORY_SEPARATOR . '.pam-telegram-web-' . bin2hex(random_bytes(12)) . '.part';
        $target = @fopen($partial, 'xb');
        if ($target === false) {
            throw new TelegramWebException("Unable to write {$path}.");
        }
        try {
            $this->rewind();
            $copied = stream_copy_to_stream($this->file, $target);
            if (!fclose($target) || $copied !== $this->bytes) {
                throw new TelegramWebException("Unable to write {$path}.");
            }
            if (!@link($partial, $path)) {
                if (file_exists($path) || is_link($path)) {
                    throw new TelegramWebException("Unable to save {$path}: it already exists.");
                }
                // A filesystem without hard links: rename() replaces a symlink instead of
                // following it, and nothing was at $path a moment ago.
                if (!@rename($partial, $path)) {
                    throw new TelegramWebException("Unable to write {$path}.");
                }
            }
        } finally {
            if (is_resource($target)) {
                fclose($target);
            }
            if (file_exists($partial)) {
                @unlink($partial);
            }
        }

        return $path;
    }

    private function rewind(): void
    {
        if (!is_resource($this->file) || !rewind($this->file)) {
            throw new TelegramWebException('The downloaded file is no longer available.');
        }
    }
}
