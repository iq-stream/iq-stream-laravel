<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\Answer;
use IQStream\StreamId;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\Transport;

use function array_keys;
use function array_map;

/**
 * An IQ-Stream server in memory, behind the client's Transport: each stream as the server holds it, and every
 * request the client made for it. The client's own publisher runs against it, from the open to the close line.
 */
final class MemoryServer implements Transport
{
    /** @var array<string, MemoryStream> */
    private array $streams = [];

    private ?Answer $refusal = null;

    /** Answers every request from now on with a refusal, as for a wrong app secret: 401 invalid_token. */
    public function refuse(int $status = 401, string $error = 'invalid_token'): void
    {
        $this->refusal = new Answer($status, ['error' => $error]);
    }

    public function stream(StreamId|string $stream): MemoryStream
    {
        $id = $stream instanceof StreamId ? $stream->value : $stream;

        return $this->streams[$id] ??= new MemoryStream();
    }

    /**
     * The ids of the streams a request was made for.
     *
     * @return list<string>
     */
    public function streams(): array
    {
        return array_map(strval(...), array_keys($this->streams));
    }

    public function open(StreamId $stream, string $token, ?int $continues = null): OpenRequest
    {
        $memory = $this->stream($stream);
        $request = new MemoryRequest($memory, $token, $this->refusal ?? $memory->admit());
        $memory->requests[] = $request;

        return $request;
    }

    public function post(StreamId $stream, string $token, string $body, float $timeout, ?int $continues = null): Answer
    {
        $memory = $this->stream($stream);
        $memory->posts[] = $body;

        $refusal = $this->refusal ?? $memory->admit();
        if ($refusal instanceof Answer) {
            return $refusal;
        }
        $memory->take($body);

        return $memory->state();
    }
}
