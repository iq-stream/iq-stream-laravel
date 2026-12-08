<?php

declare(strict_types=1);

namespace IQStream\Laravel;

use Closure;
use IQStream\Exceptions\IQError;
use IQStream\IQClient;
use IQStream\Outcome;
use IQStream\Publisher;
use IQStream\StreamId;
use Throwable;

use function array_keys;
use function array_map;

/**
 * The streams this process publishes: one publisher for each, from the first event of its answer to the last.
 *
 * A publisher that gave up has told the stream's subscribers already, and its error is thrown once: the rest of
 * that answer's events are dropped, rather than reported again for every token.
 */
final class Publishers
{
    /**
     * @var array<string, Publisher>
     */
    private array $open = [];

    /**
     * @var array<string, true> the streams whose publisher gave up, until their answer ends
     */
    private array $failed = [];

    private ?IQClient $client = null;

    /**
     * @param Closure(): IQClient $resolveClient the client, made when the first stream opens
     */
    public function __construct(private readonly Closure $resolveClient)
    {
    }

    /**
     * Sends one frame of an answer, and opens its stream on the first.
     *
     * @throws Throwable when the frame is not published: IQError, FrameTooLarge, an invalid event name
     */
    public function send(StreamId $stream, string $data, string $event): void
    {
        $id = $stream->value;
        if (isset($this->failed[$id])) {
            return;
        }

        try {
            $publisher = $this->open[$id] ??= ($this->client ??= ($this->resolveClient)())->publisher($stream);
            $publisher->send($data, $event);
        } catch (Throwable $thrown) {
            // A frame too large leaves its publisher alive. One that gave up, or a client that cannot be made, would
            // fail every frame alike.
            if (!($this->open[$id] ?? null)?->alive()) {
                $this->giveUp($id);
            }

            throw $thrown;
        }
    }

    /**
     * Closes the stream of an answer that ended.
     *
     * @throws IQError when the server does not take the close
     */
    public function close(StreamId $stream, Outcome $outcome): void
    {
        $id = $stream->value;
        $publisher = $this->open[$id] ?? null;
        unset($this->open[$id], $this->failed[$id]);

        $publisher?->close($outcome);
    }

    /**
     * Closes with `fail` every stream whose answer never ended, as when the code that ran the agent threw before
     * its last event. Called once a job, a request or a command is over.
     */
    public function closeAll(): void
    {
        $open = $this->open;
        $this->open = [];
        $this->failed = [];

        foreach ($open as $publisher) {
            try {
                $publisher->close(Outcome::Fail);
            } catch (IQError) {
                // Its subscribers end with the server's own timeout: there is no one left to tell.
            }
        }
    }

    /**
     * The ids of the streams open in this process.
     *
     * @return list<string>
     */
    public function open(): array
    {
        // An id of digits only is an integer key.
        return array_map(strval(...), array_keys($this->open));
    }

    private function giveUp(string $id): void
    {
        unset($this->open[$id]);
        $this->failed[$id] = true;
    }
}
