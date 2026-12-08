<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\Answer;
use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Transport\OpenRequest;
use IQStream\Transport\SocketTransport;
use IQStream\Transport\Transport;

/**
 * The client's own SocketTransport to the real server, taking note of the publish requests it holds open: which
 * streams they were for, and whether each was ended. Everything goes to the server as it is.
 */
final class RecordingTransport implements Transport
{
    /**
     * @var list<RecordedRequest>
     */
    private array $opened = [];

    private readonly SocketTransport $socket;

    public function __construct(ServerUrl $server)
    {
        $this->socket = new SocketTransport($server);
    }

    public function open(StreamId $stream, string $token, ?int $continues = null): OpenRequest
    {
        return $this->opened[] = new RecordedRequest($stream, $this->socket->open($stream, $token, $continues));
    }

    /**
     * Short requests, such as a question after a lost connection, go to the server unrecorded: no test reads them.
     */
    public function post(StreamId $stream, string $token, string $body, float $timeout, ?int $continues = null): Answer
    {
        return $this->socket->post($stream, $token, $body, $timeout, $continues);
    }

    /**
     * The publish requests held open for a stream, in order.
     *
     * @return list<RecordedRequest>
     */
    public function requests(StreamId $stream): array
    {
        $requests = [];
        foreach ($this->opened as $request) {
            if ($request->stream->equals($stream)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }
}
