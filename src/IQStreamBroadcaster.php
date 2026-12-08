<?php

declare(strict_types=1);

namespace IQStream\Laravel;

use Closure;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use IQStream\Outcome;
use IQStream\StreamId;
use Throwable;

use function array_map;
use function count;
use function implode;
use function json_encode;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The `iq-stream` broadcast connection. An event broadcast on a StreamChannel is a frame of that answer's
 * IQ-Stream stream, which closes with the Laravel AI SDK's last event of an answer. Every other channel, and the
 * authorization of private and presence channels, belongs to the fallback connection.
 *
 * The SDK broadcasts on the default connection, so this one is the default, and passes on what is not its own.
 *
 * @mixin Broadcaster
 */
final class IQStreamBroadcaster implements Broadcaster
{
    /** The events that end an answer of the Laravel AI SDK, and the outcome its stream closes with. */
    private const array LAST_EVENTS = [
        'stream_end' => Outcome::End,
        'stream_failed' => Outcome::Fail,
    ];

    private const int JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    private ?Broadcaster $fallback = null;

    /**
     * @param Closure(): Broadcaster $resolveFallback the connection of every other channel, made when one needs it
     */
    public function __construct(
        private readonly Publishers $publishers,
        private readonly Closure $resolveFallback,
    ) {
    }

    /**
     * Channel authorization is the fallback's: a stream needs none, since its ticket is what lets a browser read it.
     */
    public function auth($request): mixed
    {
        return $this->fallback()->auth($request);
    }

    public function validAuthenticationResponse($request, $result): mixed
    {
        return $this->fallback()->validAuthenticationResponse($request, $result);
    }

    /**
     * @param array<array-key, mixed> $channels
     * @param string $event
     * @param array<array-key, mixed> $payload
     *
     * @throws BroadcastException when a stream did not take the event; the other channels have it
     */
    public function broadcast(array $channels, $event, array $payload = []): void
    {
        $others = [];
        $failures = [];

        foreach ($channels as $channel) {
            try {
                $stream = StreamChannel::streamOf($channel);
                if ($stream instanceof StreamId) {
                    $this->publish($stream, (string) $event, $payload);
                } else {
                    $others[] = $channel;
                }
            } catch (Throwable $thrown) {
                $failures[] = $thrown;
            }
        }

        if ($others !== []) {
            $this->fallback()->broadcast($others, $event, $payload);
        }

        if ($failures !== []) {
            $messages = array_map(static fn (Throwable $thrown): string => $thrown->getMessage(), $failures);
            $what = count($failures) === 1 ? 'an IQ-Stream stream' : count($failures) . ' IQ-Stream streams';

            throw new BroadcastException("[{$event}] was not published to {$what}: " . implode(' ', $messages), 0, $failures[0]);
        }
    }

    /**
     * What the fallback connection offers, such as the channel definitions of `routes/channels.php`.
     *
     * @param array<array-key, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        return $this->fallback()->{$method}(...$parameters);
    }

    /**
     * @param array<array-key, mixed> $payload
     * @throws Throwable
     */
    private function publish(StreamId $stream, string $event, array $payload): void
    {
        // The socket id Laravel adds for toOthers() means nothing to a stream.
        unset($payload['socket']);

        try {
            $this->publishers->send($stream, json_encode($payload, self::JSON), $event);
        } finally {
            // The answer is over even when its last frame was not published.
            if (isset(self::LAST_EVENTS[$event])) {
                $this->publishers->close($stream, self::LAST_EVENTS[$event]);
            }
        }
    }

    private function fallback(): Broadcaster
    {
        return $this->fallback ??= ($this->resolveFallback)();
    }
}
