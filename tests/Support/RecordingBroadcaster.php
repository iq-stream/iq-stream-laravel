<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;

use function array_map;
use function array_values;

/**
 * The app's other broadcast connection, such as Reverb: what it was asked to broadcast and to authorize.
 */
final class RecordingBroadcaster extends Broadcaster
{
    /**
     * @var list<array{channels: list<string>, event: string, payload: array<array-key, mixed>}>
     */
    public array $broadcasts = [];

    /**
     * @var list<mixed>
     */
    public array $authorized = [];

    public function auth($request): string
    {
        $this->authorized[] = $request;

        return 'authorized by the fallback';
    }

    public function validAuthenticationResponse($request, $result): mixed
    {
        return $result;
    }

    /**
     * @param array<array-key, mixed> $channels
     * @param string $event
     * @param array<array-key, mixed> $payload
     */
    public function broadcast(array $channels, $event, array $payload = []): void
    {
        $this->broadcasts[] = [
            'channels' => array_values(array_map(static fn (mixed $channel): string => (string) $channel, $channels)),
            'event' => $event,
            'payload' => $payload,
        ];
    }
}
