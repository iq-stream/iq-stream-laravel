<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\Answer;
use IQStream\Outcome;

use function array_column;
use function count;
use function explode;
use function implode;
use function json_decode;

use const JSON_THROW_ON_ERROR;

/**
 * One stream of the MemoryServer: the frames it took, how it closed, and the requests that published it.
 */
final class MemoryStream
{
    /** @var list<array{event: ?string, data: string}> */
    public array $frames = [];

    /** How the close line closed it, while it is open null. */
    public ?Outcome $closedWith = null;

    /** @var list<MemoryRequest> the requests that held the stream open, in order */
    public array $requests = [];

    /** @var list<string> the bodies of short requests: probes, and closes from outside a publisher */
    public array $posts = [];

    /**
     * The events of the frames, in order.
     *
     * @return list<?string>
     */
    public function events(): array
    {
        return array_column($this->frames, 'event');
    }

    /**
     * The frames' data, decoded.
     *
     * @return list<array<string, mixed>>
     */
    public function payloads(): array
    {
        $payloads = [];
        foreach ($this->frames as $frame) {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($frame['data'], true, 512, JSON_THROW_ON_ERROR);
            $payloads[] = $payload;
        }

        return $payloads;
    }

    /** The text of the answer: its text_delta frames together. */
    public function text(): string
    {
        $text = [];
        foreach ($this->payloads() as $payload) {
            if (($payload['type'] ?? null) === 'text_delta') {
                $text[] = $payload['delta'];
            }
        }

        return implode('', $text);
    }

    /**
     * Takes whole lines of a body, as the server does: frames until a close line, nothing after it.
     *
     * @internal
     */
    public function take(string $bytes): void
    {
        foreach (explode("\n", $bytes) as $line) {
            if ($line === '' || $this->closedWith instanceof Outcome) {
                continue;
            }
            /** @var array{close?: string, data?: string, event?: string} $member */
            $member = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            if (isset($member['close'])) {
                $this->closedWith = Outcome::from($member['close']);

                continue;
            }
            $this->frames[] = ['event' => $member['event'] ?? null, 'data' => (string) ($member['data'] ?? '')];
        }
    }

    /** @internal */
    public function state(int $status = 200): Answer
    {
        $body = ['stream' => 'memory', 'lastEventId' => count($this->frames), 'closed' => $this->closedWith instanceof Outcome];
        if ($this->closedWith instanceof Outcome) {
            $body['outcome'] = $this->closedWith->value;
        }

        return new Answer($status, $body);
    }

    /**
     * The refusal a request gets before any of its body, or null: a closed stream takes nothing more.
     *
     * @internal
     */
    public function admit(): ?Answer
    {
        return $this->closedWith instanceof Outcome
            ? new Answer(409, ['error' => 'stream_closed', 'outcome' => $this->closedWith->value])
            : null;
    }
}
