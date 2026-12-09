<?php

declare(strict_types=1);

namespace Pam\TelegramWeb\Tests\Unit;

use Pam\TelegramWeb\Client;
use Pam\TelegramWeb\ClientOptions;
use Pam\TelegramWeb\DownloadedFile;
use Pam\TelegramWeb\Exception\TelegramWebException;
use Pam\TelegramWeb\Session;
use Pam\TelegramWeb\Tests\Support\DownloadSession;
use PHPUnit\Framework\TestCase;

final class DownloadTest extends TestCase
{
    private string $memoryLimit;
    private string $directory;

    protected function setUp(): void
    {
        $this->memoryLimit = (string) ini_get('memory_limit');
        $this->directory = sys_get_temp_dir() . '/pam-tgw-' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memoryLimit);
        foreach (scandir($this->directory) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->directory . '/' . $entry);
            }
        }
        rmdir($this->directory);
    }

    public function testAFileThreeTimesTheMemoryLimitIsStreamedToDisk(): void
    {
        $budget = 32 * 1024 * 1024;
        $size = 3 * $budget + 12_345;
        ini_set('memory_limit', (string) (memory_get_usage() + $budget));
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $session = new DownloadSession($size);
        $client = $this->client($session, new ClientOptions(maxDownloadBytes: 4 * $budget));
        $file = $client->downloadMedia(-100, 7);
        $path = $file->saveTo($this->directory);

        self::assertLessThan($budget, memory_get_peak_usage() - $before);
        self::assertSame($size, $file->size());
        self::assertSame($size, filesize($path));
        self::assertSame(hash('sha256', DownloadSession::bytes(0, 4096)), hash('sha256', (string) file_get_contents($path, length: 4096)));
        $tail = (string) file_get_contents($path, offset: $size - 1000);
        self::assertSame(DownloadSession::bytes($size - 1000, 1000), $tail);

        $reads = array_values(array_filter($session->calls, static fn (array $call): bool => $call['function'] === 'bufferRead'));
        self::assertGreaterThan(3, count($reads));
        self::assertSame('bufferDrop', $session->calls[count($session->calls) - 1]['function']);
    }

    public function testTheWholeFileIsCheckedByteForByte(): void
    {
        $size = 6 * 1024 * 1024 * 2 + 777;
        $file = $this->client(new DownloadSession($size))->downloadMedia(1, 2);

        self::assertSame(DownloadSession::bytes(0, $size), $file->contents);
        self::assertSame($file->contents, $file->contents, 'contents can be read again');
    }

    public function testAnEmptyChunkStopsTheDownload(): void
    {
        $session = new DownloadSession(13 * 1024 * 1024, 'empty');

        try {
            $this->client($session)->downloadMedia(1, 2);
            self::fail('An empty chunk must not be accepted.');
        } catch (TelegramWebException $error) {
            self::assertSame('The download was corrupted.', $error->getMessage());
        }
        self::assertSame(['download', 'bufferRead', 'bufferRead', 'bufferDrop'], array_column($session->calls, 'function'));
    }

    public function testAChunkLongerThanAskedStopsTheDownload(): void
    {
        $session = new DownloadSession(13 * 1024 * 1024, 'oversized');

        $this->expectExceptionMessage('The download was corrupted.');
        $this->client($session)->downloadMedia(1, 2);
    }

    public function testAFileOverTheLimitIsRefusedBeforeAnyRead(): void
    {
        $session = new DownloadSession(2048);

        try {
            $this->client($session, new ClientOptions(maxDownloadBytes: 1024))->downloadMedia(1, 2);
            self::fail('A file over the limit must be refused.');
        } catch (TelegramWebException $error) {
            self::assertSame('The file has 2048 bytes, more than the 1024 allowed.', $error->getMessage());
        }
        self::assertSame(1024, $session->calls[0]['arguments'][3]);
        self::assertSame(['download', 'bufferDrop'], array_column($session->calls, 'function'));
    }

    public function testTheDefaultLimitFollowsTheMemoryLimit(): void
    {
        ini_set('memory_limit', '128M');
        self::assertSame(32 * 1024 * 1024, new ClientOptions()->effectiveMaxDownloadBytes());

        ini_set('memory_limit', '1G');
        self::assertSame(100 * 1024 * 1024, new ClientOptions()->effectiveMaxDownloadBytes());

        ini_set('memory_limit', '-1');
        self::assertSame(100 * 1024 * 1024, new ClientOptions()->effectiveMaxDownloadBytes());
        self::assertSame(5, new ClientOptions(maxDownloadBytes: 5)->effectiveMaxDownloadBytes());
    }

    public function testSaveToNamesTheFileItself(): void
    {
        $saved = $this->file('shell.php', 'application/x-php', '<?php echo 1;', chatId: -100, messageId: 12)->saveTo($this->directory);
        self::assertMatchesRegularExpression('#/-100_12_[0-9a-f]{12}\.bin$#', $saved);

        $saved = $this->file('../../photo.php', 'IMAGE/JPEG', 'jpeg')->saveTo($this->directory . '/');
        self::assertSame($this->directory, dirname($saved));
        self::assertStringEndsWith('.jpg', $saved);
        self::assertSame('jpeg', file_get_contents($saved));
    }

    public function testSaveToWithTheSenderNameKeepsItInTheDirectory(): void
    {
        $saved = $this->file('../../.notes?.txt', 'text/plain', 'x')->saveTo($this->directory, keepSenderName: true);

        self::assertSame($this->directory . '/notes_.txt', $saved);
    }

    public function testSaveToNeverReplacesAnExistingFile(): void
    {
        file_put_contents($this->directory . '/listen.php', 'original');

        try {
            $this->file('listen.php', 'text/plain', 'payload')->saveTo($this->directory, keepSenderName: true);
            self::fail('An existing file must not be replaced.');
        } catch (TelegramWebException) {
        }
        self::assertSame('original', file_get_contents($this->directory . '/listen.php'));
    }

    public function testSaveAsDoesNotFollowASymlink(): void
    {
        $outside = $this->directory . '/outside.txt';
        file_put_contents($outside, 'original');
        symlink($outside, $this->directory . '/link.txt');
        symlink($this->directory . '/missing.txt', $this->directory . '/dangling.txt');

        foreach (['link.txt', 'dangling.txt'] as $name) {
            try {
                $this->file('x', 'text/plain', 'payload')->saveAs($this->directory . '/' . $name);
                self::fail("{$name}: a symlink must not be followed.");
            } catch (TelegramWebException) {
            }
        }
        self::assertSame('original', file_get_contents($outside));
        self::assertFileDoesNotExist($this->directory . '/missing.txt');
        self::assertSame(['dangling.txt', 'link.txt', 'outside.txt'], array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])), 'no partial file is left behind');
    }

    public function testSaveToNeedsAnExistingDirectory(): void
    {
        $this->expectException(TelegramWebException::class);
        $this->file('a.txt', 'text/plain', 'x')->saveTo($this->directory . '/downloads');
    }

    public function testThePasswordStaysOutOfTheTrace(): void
    {
        $password = 'correct horse battery staple';
        $session = new class () implements Session {
            public function start(\Closure $onEvent): void
            {
            }

            public function pump(float $timeout): void
            {
            }

            public function call(string $function, #[\SensitiveParameter] array $arguments = [], float $timeout = 30.0): mixed
            {
                // Stands for the browser library, whose evaluate() gets the script with the password.
                return $this->evaluate('submitPassword(' . json_encode($arguments) . ')');
            }

            public function close(): void
            {
            }

            private function evaluate(string $expression): never
            {
                throw new \RuntimeException('Telegram Web did not finish submitPassword() in 30 s.');
            }
        };
        $previous = ini_set('zend.exception_ignore_args', '0');
        $client = new Client(session: $session);
        $client->initialize();

        try {
            $client->submitPassword($password);
            self::fail('The call must fail.');
        } catch (TelegramWebException $error) {
            self::assertSame('Telegram Web did not finish submitPassword() in 30 s.', $error->getMessage());
            self::assertNull($error->getPrevious());
            self::assertStringNotContainsString($password, print_r($error->getTrace(), true));
            self::assertStringNotContainsString($password, (string) $error);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    private function client(Session $session, ClientOptions $options = new ClientOptions(maxDownloadBytes: 64 * 1024 * 1024)): Client
    {
        $client = new Client($options, $session);
        $client->initialize();

        return $client;
    }

    private function file(string $name, string $mime, string $contents, int $chatId = 1, int $messageId = 2): DownloadedFile
    {
        $stream = tmpfile();
        self::assertIsResource($stream);
        fwrite($stream, $contents);

        return new DownloadedFile($name, $mime, $stream, strlen($contents), $chatId, $messageId);
    }
}
