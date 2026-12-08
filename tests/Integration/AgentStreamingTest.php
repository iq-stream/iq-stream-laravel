<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Integration;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Support\Facades\Exceptions;
use IQStream\IQClient;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\Fixtures\Assistant;
use IQStream\Laravel\Tests\Fixtures\FailingAssistant;
use RuntimeException;

use function array_column;
use function array_map;
use function array_slice;
use function array_unique;
use function json_decode;
use function str_contains;
use function str_repeat;

/**
 * Agents of the Laravel AI SDK, broadcast with its own methods on a StreamChannel, against the real server: each
 * answer is one stream, opened on its first event and closed with its last, as a browser that subscribed with the
 * ticket receives it.
 */
final class AgentStreamingTest extends ServerTestCase
{
    /**
     * The events of a faked answer of three words.
     */
    private const array ANSWER = ['stream_start', 'text_start', 'text_delta', 'text_delta', 'text_delta', 'text_end', 'stream_end'];

    /**
     * @throws BindingResolutionException
     */
    public function testAnAnswerBroadcastOnTheQueueReachesTheBrowserAndEndsItsStream(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $events = $browser->events();
        $this->assertSame([...self::ANSWER, 'iq:end'], self::names($events));
        $this->assertSame('{"lastEventId":7}', $events[7]['data']);
        $this->assertSame('Hello from IQ-Stream', self::text($events));
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAnAnswerBroadcastNowReachesTheBrowserAndEndsItsStream(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        $response = (new Assistant())->broadcastNow('Say hello', new StreamChannel($ticket));

        $events = $browser->events();
        $this->assertSame('Hello from IQ-Stream', $response->text);
        $this->assertSame([...self::ANSWER, 'iq:end'], self::names($events));
        $this->assertSame('Hello from IQ-Stream', self::text($events));
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    public function testEachEventReachesTheBrowserAsTheSdkBroadcastsIt(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $frames = array_slice($browser->events(), 0, -1);
        $payloads = array_map(static fn (array $frame): array => json_decode($frame['data'], true), $frames);
        $this->assertSame(self::names($frames), array_column($payloads, 'type'));
        $this->assertNotNull($payloads[0]['invocation_id']);
        $this->assertCount(1, array_unique(array_column($payloads, 'invocation_id')), 'One answer, one invocation.');
        foreach ($payloads as $payload) {
            $this->assertArrayNotHasKey('socket', $payload);
        }
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAnAgentThatFailsOnTheQueueEndsItsStreamWithFail(): void
    {
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        try {
            (new FailingAssistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException $failure) {
            $this->assertSame(FailingAssistant::ERROR, $failure->getMessage());
        }

        $events = $browser->events();
        $this->assertSame(['stream_start', 'text_start', 'text_delta', 'stream_failed', 'iq:fail'], self::names($events));
        $this->assertSame('{"reason":"publisher","lastEventId":4}', $events[4]['data']);
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAnAgentThatFailsInTheRequestHasItsStreamEndedWithFailWhenTheRequestIsOver(): void
    {
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        try {
            (new FailingAssistant())->broadcastNow('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException) {
            // Broadcast in the request, a failure sends no last event: the stream is still open.
        }
        $this->assertSame([$ticket->streamId->value], $this->publishers()->open());
        $this->assertRequestOpen($ticket->streamId);

        $this->app->terminate();

        $events = $browser->events();
        $this->assertSame(['stream_start', 'text_start', 'text_delta', 'iq:fail'], self::names($events));
        $this->assertSame('{"reason":"publisher","lastEventId":3}', $events[3]['data']);
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAStreamTheServerRefusesIsReportedOnceAndTheAgentStillAnswers(): void
    {
        Exceptions::fake();
        [$client, $transport] = $this->clientWith('a-wrong-secret-0123456789abcdef0123');
        $this->app->instance(IQClient::class, $client);
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        $response = (new Assistant())->broadcastNow('Say hello', new StreamChannel($ticket));

        $this->assertSame('Hello from IQ-Stream', $response->text);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (BroadcastException $reported): bool => str_contains($reported->getMessage(), 'was not published to an IQ-Stream stream'));
        $this->assertCount(1, $transport->requests($ticket->streamId), 'The rest of the answer makes no request.');
        $this->assertSame([], $this->publishers()->open());
    }

    public function testAFrameTooLargeIsReportedAndTheStreamGoesOnToItsEnd(): void
    {
        Exceptions::fake();
        Assistant::fake([str_repeat('x', 70_000)]);
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        (new Assistant())->broadcastOnQueue('Say a lot', new StreamChannel($ticket));

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(static fn (BroadcastException $reported): bool => str_contains($reported->getMessage(), '[text_delta]'));
        $events = $browser->events();
        $this->assertSame(['stream_start', 'text_start', 'text_end', 'stream_end', 'iq:end'], self::names($events));
        $this->assertSame('{"lastEventId":4}', $events[4]['data']);
        $this->assertOneRequestEnded($ticket->streamId);
    }

    public function testEachAnswerHasAStreamOfItsOwn(): void
    {
        Assistant::fake(['First answer', 'Second answer']);
        [$first, $second] = [IQStream::ticket(), IQStream::ticket()];
        [$firstBrowser, $secondBrowser] = [$this->browser($first), $this->browser($second)];

        (new Assistant())->broadcastOnQueue('One', new StreamChannel($first));
        (new Assistant())->broadcastOnQueue('Two', new StreamChannel($second));

        $this->assertSame('First answer', self::text($firstBrowser->events()));
        $this->assertSame('Second answer', self::text($secondBrowser->events()));
        $this->assertOneRequestEnded($first->streamId);
        $this->assertOneRequestEnded($second->streamId);
    }
}
