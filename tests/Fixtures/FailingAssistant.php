<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Fixtures;

use Laravel\Ai\Approvals\Decisions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\AgentInput;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Promptable;
use Laravel\Ai\Responses\StreamableAgentResponse;
use Laravel\Ai\Streaming\Events\StreamStart;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextStart;
use RuntimeException;

use function time;

/** An agent whose provider goes away in the middle of the answer, after its first words. */
final class FailingAssistant implements Agent
{
    use Promptable;

    public const string ERROR = 'The provider went away.';

    public function instructions(): string
    {
        return 'You are a helpful assistant.';
    }

    /**
     * @param array<array-key, mixed> $attachments
     * @param Lab|array<array-key, mixed>|string|null $provider
     */
    public function stream(
        AgentInput|UserMessage|Decisions|string $prompt,
        array $attachments = [],
        Lab|array|string|null $provider = null,
        ?string $model = null,
        ?int $timeout = null,
    ): StreamableAgentResponse {
        return new StreamableAgentResponse('invocation', static function (): iterable {
            yield new StreamStart('event-1', 'openai', 'gpt-test', time());
            yield new TextStart('event-2', 'message-1', time());
            yield new TextDelta('event-3', 'message-1', 'Hello', time());

            throw new RuntimeException(self::ERROR);
        });
    }
}
