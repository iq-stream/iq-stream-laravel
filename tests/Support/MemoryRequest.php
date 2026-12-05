<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\Answer;
use IQStream\Transport\OpenRequest;

/**
 * A publish request held open in the MemoryServer: what was written into it, and whether its body was ended.
 */
final class MemoryRequest implements OpenRequest
{
    public string $body = '';

    /** Whether the client ended the body, which a close does once its close line is in. */
    public bool $ended = false;

    /** Whether the client dropped the connection without ending the body. */
    public bool $destroyed = false;

    public function __construct(
        private readonly MemoryStream $stream,
        public readonly string $token,
        private ?Answer $answer,
    ) {
    }

    public function write(string $bytes): bool
    {
        if ($this->answer instanceof Answer || $this->ended || $this->destroyed) {
            return false;
        }
        $this->body .= $bytes;
        $this->stream->take($bytes);

        return true;
    }

    public function settled(): bool
    {
        return $this->answer instanceof Answer || $this->destroyed;
    }

    public function end(): void
    {
        $this->ended = true;
        $this->answer ??= $this->stream->state();
    }

    public function answer(float $timeout): Answer
    {
        return $this->answer ?? Answer::none('the request was not answered');
    }

    public function destroy(): void
    {
        $this->destroyed = true;
    }
}
