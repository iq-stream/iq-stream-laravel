<?php

/**
 * An IQ-Stream server reduced to what publishing needs, over real sockets, for tests/Integration/SocketTest:
 *
 *   php fake-server.php <record file>
 *
 * It prints "PORT <n>" once it listens, then takes publish requests one connection after another: a chunked body
 * of NDJSON lines held open by a publisher, or a short one with a Content-Length. It answers each as the server
 * does, and stops once a stream is closed, or after five seconds without a connection. What each connection
 * sent, and what it was answered, is written to the record file as JSON.
 */

declare(strict_types=1);

[, $record] = $argv;

$server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    \fwrite(\STDERR, "cannot listen: {$errstr}\n");
    exit(1);
}
$name = (string) \stream_socket_get_name($server, false);
echo 'PORT ' . \substr($name, \strrpos($name, ':') + 1) . "\n";

/** @var array<string, array{frames: int, outcome: ?string}> $streams */
$streams = [];
/** @var list<array{head: string, lines: list<string>, ended: bool, status: int}> $connections */
$connections = [];

/** Reads from the client until `$enough` says the bytes so far are enough, the client closes, or 10 s pass. */
$read = static function ($client, string $received, callable $enough): array {
    $deadline = \microtime(true) + 10;
    while (!$enough($received) && \microtime(true) < $deadline) {
        $streams = [$client];
        $none = null;
        if (\stream_select($streams, $none, $none, 0, 50_000) === 0) {
            continue;
        }
        $data = \fread($client, 65536);
        if ($data === false || ($data === '' && \feof($client))) {
            return [$received, false];
        }
        $received .= $data;
    }

    return [$received, $enough($received)];
};

/** The lines of a chunked body, and whether its last chunk came. */
$unchunk = static function (string $body): array {
    $data = '';
    $offset = 0;
    while (($lineEnd = \strpos($body, "\r\n", $offset)) !== false) {
        $size = \hexdec(\substr($body, $offset, $lineEnd - $offset));
        if ($size === 0) {
            return [$data, true];
        }
        $data .= \substr($body, $lineEnd + 2, (int) $size);
        $offset = $lineEnd + 2 + (int) $size + 2;
    }

    return [$data, false];
};

while (true) {
    $client = @\stream_socket_accept($server, 5);
    if ($client === false) {
        break;
    }
    \stream_set_blocking($client, false);

    [$bytes] = $read($client, '', static fn (string $bytes): bool => \str_contains($bytes, "\r\n\r\n"));
    $headEnd = (int) \strpos($bytes, "\r\n\r\n");
    $head = \substr($bytes, 0, $headEnd);
    $path = \explode(' ', $head)[1] ?? '/';

    if (\preg_match('/^Content-Length: (\d+)/mi', $head, $match) === 1) {
        $length = (int) $match[1];
        [$bytes, $ended] = $read($client, $bytes, static fn (string $bytes): bool => \strlen($bytes) >= $headEnd + 4 + $length);
        $data = \substr($bytes, $headEnd + 4, $length);
    } else {
        [$bytes] = $read($client, $bytes, static fn (string $bytes): bool => \str_ends_with($bytes, "\r\n0\r\n\r\n"));
        [$data, $ended] = $unchunk(\substr($bytes, $headEnd + 4));
    }

    $stream = $streams[$path] ??= ['frames' => 0, 'outcome' => null];
    $closedBefore = $stream['outcome'] !== null;
    $lines = [];
    foreach (\explode("\n", $data) as $line) {
        if ($line === '') {
            continue;
        }
        $lines[] = $line;
        $member = \json_decode($line, true);
        if ($stream['outcome'] !== null) {
            continue;
        }
        if (isset($member['close'])) {
            $stream['outcome'] = $member['close'];
        } else {
            $stream['frames']++;
        }
    }
    $streams[$path] = $stream;

    $status = $closedBefore ? 409 : 200;
    $body = $closedBefore
        ? ['error' => 'stream_closed', 'outcome' => $stream['outcome']]
        : ['stream' => \ltrim($path, '/'), 'lastEventId' => $stream['frames'], 'closed' => $stream['outcome'] !== null];
    if (!$closedBefore && $stream['outcome'] !== null) {
        $body['outcome'] = $stream['outcome'];
    }
    if ($ended) {
        $json = \json_encode($body, \JSON_THROW_ON_ERROR);
        \stream_set_blocking($client, true);
        \fwrite($client, "HTTP/1.1 {$status} OK\r\nContent-Type: application/json\r\nConnection: close\r\nContent-Length: " . \strlen($json) . "\r\n\r\n{$json}");
    } else {
        $status = 0;
    }
    \fclose($client);

    $connections[] = ['head' => $head, 'lines' => $lines, 'ended' => $ended, 'status' => $status];
    if ($stream['outcome'] !== null) {
        break;
    }
}

\file_put_contents($record, \json_encode($connections, \JSON_THROW_ON_ERROR));
