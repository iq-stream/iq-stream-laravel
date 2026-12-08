<?php

declare(strict_types=1);

namespace IQStream\Laravel;

use Illuminate\Broadcasting\Channel;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\StreamId;
use IQStream\Ticket;

use function str_starts_with;
use function strlen;
use function substr;

/**
 * The channel of one answer: what is broadcast on it goes to the IQ-Stream stream of the ticket it was made from.
 */
final class StreamChannel extends Channel
{
    /** What the name of a stream's channel starts with. A stream id has no dot, so no other channel is taken. */
    public const string PREFIX = 'iq-stream.';

    public function __construct(Ticket|StreamId|string $stream)
    {
        $id = match (true) {
            $stream instanceof Ticket => $stream->streamId,
            $stream instanceof StreamId => $stream,
            default => new StreamId($stream),
        };

        parent::__construct(self::PREFIX . $id->value);
    }

    /**
     * The stream a channel leads to, or null for a channel of another kind.
     *
     * @throws InvalidArgumentException for a channel named as a stream's, with an invalid id
     */
    public static function streamOf(Channel|string $channel): ?StreamId
    {
        $name = (string) $channel;

        return str_starts_with($name, self::PREFIX) ? new StreamId(substr($name, strlen(self::PREFIX))) : null;
    }
}
