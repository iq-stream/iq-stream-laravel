<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Integration;

use Closure;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Broadcast;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A stream through the `iq-stream` connection, event by event, against the real server: it opens with the first
 * event of an answer and closes with the last, and is closed with `fail` when the answer never ended.
 */
final class StreamLifecycleTest extends ServerTestCase
{
    /**
     * @throws BindingResolutionException
     */
    public function testAStreamOpensWithTheFirstEventAndStaysOpenUntilTheLastOne(): void
    {
        $ticket = IQStream::ticket();
        $channel = new StreamChannel($ticket);
        $browser = $this->browser($ticket);

        Broadcast::on($channel)->as('stream_start')->with(['type' => 'stream_start'])->sendNow();
        Broadcast::on($channel)->as('text_delta')->with(['type' => 'text_delta', 'delta' => 'Hi'])->sendNow();

        $this->assertSame([$ticket->streamId->value], $this->publishers()->open());
        $this->assertRequestOpen($ticket->streamId);

        Broadcast::on($channel)->as('stream_end')->with(['type' => 'stream_end'])->sendNow();

        $events = $browser->events();
        $this->assertSame(['stream_start', 'text_delta', 'stream_end', 'iq:end'], self::names($events));
        $this->assertSame('{"lastEventId":3}', $events[3]['data']);
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @param Closure(self): void $over
     * @throws BindingResolutionException
     */
    #[DataProvider('ends')]
    public function testAStreamWhoseAnswerNeverEndedIsClosedWithFail(Closure $over): void
    {
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);
        Broadcast::on(new StreamChannel($ticket))->as('text_delta')->with(['type' => 'text_delta', 'delta' => 'Hi'])->sendNow();

        $over($this);

        $events = $browser->events();
        $this->assertSame(['text_delta', 'iq:fail'], self::names($events));
        $this->assertSame('{"reason":"publisher","lastEventId":1}', $events[1]['data']);
        $this->assertOneRequestEnded($ticket->streamId);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function ends(): iterable
    {
        yield 'the queue worker moves on to its next job' => [static function (self $test): void {
            event(new Looping('redis', 'default'));
        }];
        yield 'the queue worker stops' => [static function (self $test): void {
            event(new WorkerStopping());
        }];
        yield 'the request or the command is over' => [static function (self $test): void {
            $test->app->terminate();
        }];
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAnEventOnAStreamAndOtherChannelsReachesEach(): void
    {
        $this->fallBackTo('recording');
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        Broadcast::on([new StreamChannel($ticket), new Channel('news'), new PrivateChannel('orders.1')])
            ->as('text_delta')->with(['delta' => 'Hello'])->sendNow();
        Broadcast::on(new StreamChannel($ticket))->as('stream_end')->with([])->sendNow();

        $events = $browser->events();
        $this->assertSame(['text_delta', 'stream_end', 'iq:end'], self::names($events));
        $this->assertSame('{"delta":"Hello"}', $events[0]['data']);
        $this->assertSame(['news', 'private-orders.1'], $this->fallback->broadcasts[0]['channels']);
    }

    public function testAnEventOnTwoStreamsReachesTheBrowsersOfEach(): void
    {
        [$first, $second] = [IQStream::ticket(), IQStream::ticket()];
        [$firstBrowser, $secondBrowser] = [$this->browser($first), $this->browser($second)];
        $channels = [new StreamChannel($first), new StreamChannel($second)];

        Broadcast::on($channels)->as('text_delta')->with(['delta' => 'Hi'])->sendNow();
        Broadcast::on($channels)->as('stream_end')->with([])->sendNow();

        $this->assertSame(['text_delta', 'stream_end', 'iq:end'], self::names($firstBrowser->events()));
        $this->assertSame(['text_delta', 'stream_end', 'iq:end'], self::names($secondBrowser->events()));
        $this->assertOneRequestEnded($first->streamId);
        $this->assertOneRequestEnded($second->streamId);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testTheSocketOfToOthersDoesNotReachTheBrowser(): void
    {
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);
        $connection = $this->app->make(BroadcastManager::class)->connection('iq-stream');

        $connection->broadcast([new StreamChannel($ticket)], 'text_delta', ['delta' => 'Hi', 'socket' => '123.456']);
        $connection->broadcast([new StreamChannel($ticket)], 'stream_end', []);

        $this->assertSame('{"delta":"Hi"}', $browser->events()[0]['data']);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testTheFallbackIsMadeOnlyWhenAnotherChannelNeedsIt(): void
    {
        $this->app->make(BroadcastManager::class)->extend('broken', fn (): never => throw new RuntimeException('Not configured.'));
        $this->app->make('config')->set('broadcasting.connections.broken', ['driver' => 'broken']);
        $this->fallBackTo('broken');
        $ticket = IQStream::ticket();
        $browser = $this->browser($ticket);

        Broadcast::on(new StreamChannel($ticket))->as('stream_end')->with([])->sendNow();

        $this->assertSame(['stream_end', 'iq:end'], self::names($browser->events()));
    }
}
