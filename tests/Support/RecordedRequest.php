<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\Answer;
use IQStream\StreamId;
use IQStream\Transport\OpenRequest;

/**
 * A publish request to the real server, as the RecordingTransport saw it: whether its body was ended, as a close
 * does once its close line is in, or its connection dropped.
 */
final class RecordedRequest implements OpenRequest
{
    public bool $ended = false;

    public bool $destroyed = false;

    public function __construct(
        public readonly StreamId $stream,
        private readonly OpenRequest $request,
    ) {
    }

    public function write(string $bytes): bool
    {
        return $this->request->write($bytes);
    }

    public function settled(): bool
    {
        return $this->request->settled();
    }

    public function end(): void
    {
        $this->ended = true;
        $this->request->end();
    }

    public function answer(float $timeout): Answer
    {
        return $this->request->answer($timeout);
    }

    public function destroy(): void
    {
        $this->destroyed = true;
        $this->request->destroy();
    }
}
