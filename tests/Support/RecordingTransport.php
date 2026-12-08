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
 * The client's own SocketTransport to the real server, taking note of the requests it makes: which streams it
 * opened, and whether each request was ended. Everything goes to the server as it is.
 */
final class RecordingTransport implements Transport
{
    /**
     * @var list<RecordedRequest>
     */
    private array $opened = [];

    /**
     * @var list<array{stream: string, body: string}>
     */
    private array $posted = [];

    private readonly SocketTransport $socket;

    public function __construct(ServerUrl $server)
    {
        $this->socket = new SocketTransport($server);
    }

    public function open(StreamId $stream, string $token, ?int $continues = null): OpenRequest
    {
        return $this->opened[] = new RecordedRequest($stream, $this->socket->open($stream, $token, $continues));
    }

    public function post(StreamId $stream, string $token, string $body, float $timeout, ?int $continues = null): Answer
    {
        $this->posted[] = ['stream' => $stream->value, 'body' => $body];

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

    /**
     * The bodies of the short requests made for a stream: probes, and closes from outside a publisher.
     *
     * @return list<string>
     */
    public function posts(StreamId $stream): array
    {
        $posts = [];
        foreach ($this->posted as $post) {
            if ($post['stream'] === $stream->value) {
                $posts[] = $post['body'];
            }
        }

        return $posts;
    }
}
