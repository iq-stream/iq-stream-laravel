<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Exceptions;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\Fixtures\Assistant;
use IQStream\Laravel\Tests\Fixtures\FailingAssistant;
use IQStream\Laravel\Tests\TestCase;
use IQStream\Outcome;
use RuntimeException;

use function array_column;
use function array_unique;
use function str_contains;
use function str_repeat;

/**
 * Agents of the Laravel AI SDK, broadcast with its own methods on a StreamChannel: each answer is one stream,
 * opened on its first event and closed with its last.
 */
final class AgentStreamingTest extends TestCase
{
    /** The events of a faked answer of three words. */
    private const ANSWER = ['stream_start', 'text_start', 'text_delta', 'text_delta', 'text_delta', 'text_end', 'stream_end'];

    public function testAnAnswerBroadcastOnTheQueueIsOneStreamThatClosesWithEndWhenTheAnswerEnds(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $stream = $this->server->stream($ticket->streamId);
        $this->assertCount(1, $stream->requests, 'The whole answer goes through one request.');
        $this->assertTrue($stream->requests[0]->ended, 'The request ends after the close line.');
        $this->assertSame(Outcome::End, $stream->closedWith);
        $this->assertSame(self::ANSWER, $stream->events());
        $this->assertSame('Hello from IQ-Stream', $stream->text());
        $this->assertSame([], $this->publishers()->open());
    }

    public function testAnAnswerBroadcastNowIsOneStreamThatClosesWithEndWhenTheAnswerEnds(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        $response = (new Assistant())->broadcastNow('Say hello', new StreamChannel($ticket));

        $stream = $this->server->stream($ticket->streamId);
        $this->assertSame('Hello from IQ-Stream', $response->text);
        $this->assertCount(1, $stream->requests);
        $this->assertTrue($stream->requests[0]->ended);
        $this->assertSame(Outcome::End, $stream->closedWith);
        $this->assertSame(self::ANSWER, $stream->events());
        $this->assertSame([], $this->publishers()->open());
    }

    public function testEachFrameIsTheEventTheSdkBroadcastsUnderItsName(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $stream = $this->server->stream($ticket->streamId);
        $payloads = $stream->payloads();
        $this->assertSame($stream->events(), array_column($payloads, 'type'));
        $this->assertCount(1, array_unique(array_column($payloads, 'invocation_id')), 'One answer, one invocation.');
        $this->assertNotNull($payloads[0]['invocation_id']);
        foreach ($payloads as $payload) {
            $this->assertArrayNotHasKey('socket', $payload);
        }
    }

    public function testAnAnswerWhoseAgentFailsOnTheQueueClosesItsStreamWithFail(): void
    {
        $ticket = IQStream::ticket();

        try {
            (new FailingAssistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException $failure) {
            $this->assertSame(FailingAssistant::ERROR, $failure->getMessage());
        }

        $stream = $this->server->stream($ticket->streamId);
        $this->assertSame(['stream_start', 'text_start', 'text_delta', 'stream_failed'], $stream->events());
        $this->assertSame(Outcome::Fail, $stream->closedWith);
        $this->assertCount(1, $stream->requests);
        $this->assertTrue($stream->requests[0]->ended);
        $this->assertSame([], $this->publishers()->open());
    }

    public function testAnAnswerWhoseAgentFailsInTheRequestIsClosedWithFailWhenTheRequestEnds(): void
    {
        $ticket = IQStream::ticket();

        try {
            (new FailingAssistant())->broadcastNow('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException) {
            // Broadcast in the request, a failure sends no last event: the stream is still open.
        }
        $stream = $this->server->stream($ticket->streamId);
        $this->assertNull($stream->closedWith);
        $this->assertSame([$ticket->streamId->value], $this->publishers()->open());

        $this->app->terminate();

        $this->assertSame(['stream_start', 'text_start', 'text_delta'], $stream->events());
        $this->assertSame(Outcome::Fail, $stream->closedWith);
        $this->assertSame([], $this->publishers()->open());
    }

    public function testAStreamTheServerRefusesIsReportedOnceAndTheAgentStillAnswers(): void
    {
        Exceptions::fake();
        $this->server->refuse(401, 'invalid_token');
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        $response = (new Assistant())->broadcastNow('Say hello', new StreamChannel($ticket));

        $this->assertSame('Hello from IQ-Stream', $response->text);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (BroadcastException $reported): bool => str_contains($reported->getMessage(), '[stream_start]'));
        $this->assertCount(1, $this->server->stream($ticket->streamId)->requests, 'The rest of the answer makes no request.');
        $this->assertSame([], $this->publishers()->open());
    }

    public function testAFrameTooLargeIsReportedAndTheStreamGoesOnToItsEnd(): void
    {
        Exceptions::fake();
        Assistant::fake([str_repeat('x', 70_000)]);
        $ticket = IQStream::ticket();

        (new Assistant())->broadcastOnQueue('Say a lot', new StreamChannel($ticket));

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (BroadcastException $reported): bool => str_contains($reported->getMessage(), '[text_delta]'));
        $stream = $this->server->stream($ticket->streamId);
        $this->assertSame(['stream_start', 'text_start', 'text_end', 'stream_end'], $stream->events());
        $this->assertSame(Outcome::End, $stream->closedWith);
        $this->assertCount(1, $stream->requests);
    }

    public function testEachAnswerHasAStreamOfItsOwn(): void
    {
        Assistant::fake(['First answer', 'Second answer']);
        $first = IQStream::ticket();
        $second = IQStream::ticket();

        (new Assistant())->broadcastOnQueue('One', new StreamChannel($first));
        (new Assistant())->broadcastOnQueue('Two', new StreamChannel($second));

        $this->assertSame('First answer', $this->server->stream($first->streamId)->text());
        $this->assertSame('Second answer', $this->server->stream($second->streamId)->text());
        $this->assertSame(Outcome::End, $this->server->stream($first->streamId)->closedWith);
        $this->assertSame(Outcome::End, $this->server->stream($second->streamId)->closedWith);
    }
}
