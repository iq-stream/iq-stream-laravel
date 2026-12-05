<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use RuntimeException;

use function fclose;
use function fgets;
use function file_get_contents;
use function is_array;
use function is_resource;
use function json_decode;
use function preg_match;
use function proc_close;
use function proc_open;
use function stream_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const PHP_BINARY;

/**
 * Runs tests/Fixtures/fake-server.php in a process of its own, so that the client under test can block on its
 * socket while the server reads and answers.
 */
final class FakeServer
{
    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private function __construct(
        public readonly int $port,
        private readonly string $record,
        private readonly mixed $process,
        private readonly array $pipes,
    ) {
    }

    public static function start(): self
    {
        $record = (string) tempnam(sys_get_temp_dir(), 'iq-fake-');
        $process = proc_open([PHP_BINARY, __DIR__ . '/../Fixtures/fake-server.php', $record], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the fake server.');
        }

        $line = (string) fgets($pipes[1]);
        if (preg_match('/^PORT (\d+)$/', trim($line), $match) !== 1) {
            throw new RuntimeException('The fake server did not start: ' . stream_get_contents($pipes[2]));
        }

        return new self((int) $match[1], $record, $process, $pipes);
    }

    public function url(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    /**
     * Waits for the server to stop, and returns each connection it took: the request head, the NDJSON lines of
     * the body, whether the body was ended, and the status it was answered with (0 for none).
     *
     * @return list<array{head: string, lines: list<string>, ended: bool, status: int}>
     */
    public function connections(): array
    {
        $this->stop();
        $connections = json_decode((string) file_get_contents($this->record), true);
        @unlink($this->record);

        return is_array($connections) ? $connections : [];
    }

    public function __destruct()
    {
        $this->stop();
        @unlink($this->record);
    }

    private function stop(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }
}
