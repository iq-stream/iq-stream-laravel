<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Closure;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\Facades\Broadcast;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\TestCase;
use IQStream\Outcome;
use IQStream\StreamId;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The `iq-stream` connection as the app's default: streams for the agents, and every other channel for the
 * connection the app had before.
 */
final class BroadcastingTest extends TestCase
{
    public function testAnEventOnAnotherChannelGoesToTheFallbackAndOpensNoStream(): void
    {
        $this->fallBackTo('recording');

        Broadcast::on(new PrivateChannel('orders.1'))->as('order_shipped')->with(['id' => 1])->sendNow();

        $this->assertSame([], $this->server->streams());
        $this->assertCount(1, $this->fallback->broadcasts);
        $this->assertSame(['private-orders.1'], $this->fallback->broadcasts[0]['channels']);
        $this->assertSame('order_shipped', $this->fallback->broadcasts[0]['event']);
        $this->assertSame(1, $this->fallback->broadcasts[0]['payload']['id']);
    }

    public function testAnEventOnAStreamAndOtherChannelsReachesEach(): void
    {
        $this->fallBackTo('recording');
        $stream = StreamId::random();

        Broadcast::on([new StreamChannel($stream), new Channel('news'), new PrivateChannel('orders.1')])
            ->as('text_delta')->with(['delta' => 'Hello'])->sendNow();

        $this->assertSame([['event' => 'text_delta', 'data' => '{"delta":"Hello"}']], $this->server->stream($stream)->frames);
        $this->assertSame(['news', 'private-orders.1'], $this->fallback->broadcasts[0]['channels']);
    }

    public function testAnEventOnTwoStreamsIsAFrameOfEach(): void
    {
        [$first, $second] = [StreamId::random(), StreamId::random()];

        Broadcast::on([new StreamChannel($first), new StreamChannel($second)])->as('text_delta')->with(['delta' => 'Hi'])->sendNow();

        $this->assertSame(['text_delta'], $this->server->stream($first)->events());
        $this->assertSame(['text_delta'], $this->server->stream($second)->events());
    }

    public function testChannelRulesAndAuthorizationBelongToTheFallback(): void
    {
        $this->fallBackTo('recording');
        $request = Request::create('/broadcasting/auth', 'POST');

        Broadcast::channel('orders.{id}', static fn (): bool => true);

        $this->assertArrayHasKey('orders.{id}', $this->fallback->getChannels()->all());
        $this->assertSame('authorized by the fallback', Broadcast::auth($request));
        $this->assertSame([$request], $this->fallback->authorized);
    }

    public function testWithoutAFallbackOtherChannelsAreDropped(): void
    {
        $this->fallBackTo(null);

        Broadcast::channel('orders.{id}', static fn (): bool => true);
        Broadcast::on(new PrivateChannel('orders.1'))->as('order_shipped')->with(['id' => 1])->sendNow();

        $this->assertSame([], $this->server->streams());
        $this->assertSame([], $this->fallback->broadcasts);
    }

    public function testTheFallbackCannotBeAnIQStreamConnection(): void
    {
        $this->fallBackTo('iq-stream');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The IQ-Stream fallback [iq-stream] is an IQ-Stream connection');

        Broadcast::on(new Channel('news'))->as('headline')->with([])->sendNow();
    }

    public function testTheSocketOfToOthersIsNotPartOfTheFrame(): void
    {
        $stream = StreamId::random();

        $this->app->make(BroadcastManager::class)->connection('iq-stream')
            ->broadcast([new StreamChannel($stream)], 'text_delta', ['delta' => 'Hi', 'socket' => '123.456']);

        $this->assertSame('{"delta":"Hi"}', $this->server->stream($stream)->frames[0]['data']);
    }

    public function testAChannelNamedAsAStreamWithAnInvalidIdIsNotPublished(): void
    {
        $this->expectException(BroadcastException::class);
        $this->expectExceptionMessage('Invalid stream id');

        $this->app->make(BroadcastManager::class)->connection('iq-stream')
            ->broadcast([new Channel('iq-stream.not a stream id')], 'text_delta', ['delta' => 'Hi']);
    }

    public function testAStreamOpensWithTheFirstEventAndStaysOpenUntilTheLastOne(): void
    {
        $stream = StreamId::random();
        $channel = new StreamChannel($stream);

        Broadcast::on($channel)->as('stream_start')->with(['type' => 'stream_start'])->sendNow();
        Broadcast::on($channel)->as('text_delta')->with(['type' => 'text_delta', 'delta' => 'Hi'])->sendNow();

        $memory = $this->server->stream($stream);
        $this->assertCount(1, $memory->requests);
        $this->assertNull($memory->closedWith);
        $this->assertFalse($memory->requests[0]->ended);
        $this->assertSame([$stream->value], $this->publishers()->open());

        Broadcast::on($channel)->as('stream_end')->with(['type' => 'stream_end'])->sendNow();

        $this->assertSame(Outcome::End, $memory->closedWith);
        $this->assertTrue($memory->requests[0]->ended);
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @param Closure(self): void $over
     */
    #[DataProvider('ends')]
    public function testAStreamWhoseAnswerNeverEndedIsClosedWithFail(Closure $over): void
    {
        $stream = StreamId::random();
        Broadcast::on(new StreamChannel($stream))->as('text_delta')->with(['type' => 'text_delta', 'delta' => 'Hi'])->sendNow();

        $over($this);

        $this->assertSame(Outcome::Fail, $this->server->stream($stream)->closedWith);
        $this->assertSame(['text_delta'], $this->server->stream($stream)->events());
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @return iterable<string, array{Closure(self): void}>
     */
    public static function ends(): iterable
    {
        yield 'the queue worker moves on to its next job' => [static fn (self $test): mixed => event(new Looping('redis', 'default'))];
        yield 'the queue worker stops' => [static fn (self $test): mixed => event(new WorkerStopping())];
        yield 'the request or the command is over' => [static function (self $test): void {
            $test->app->terminate();
        }];
    }

    public function testAnAppThatBroadcastsNothingOnAStreamNeedsNoIQStreamSettings(): void
    {
        $this->fallBackTo('recording');
        $this->app->make('config')->set('iq-stream.url', null);
        $this->app->forgetInstance(\IQStream\IQClient::class);

        Broadcast::on(new Channel('news'))->as('headline')->with([])->sendNow();
        $this->app->terminate();

        $this->assertCount(1, $this->fallback->broadcasts);
    }

    public function testAStreamWithoutIQStreamSettingsSaysWhatIsMissing(): void
    {
        $this->app->make('config')->set('iq-stream.url', null);
        $this->app->forgetInstance(\IQStream\IQClient::class);

        try {
            Broadcast::on(new StreamChannel(StreamId::random()))->as('stream_start')->with([])->sendNow();
            $this->fail('The event should not have been published.');
        } catch (BroadcastException $failure) {
            $this->assertStringContainsString('Set IQ_STREAM_URL', $failure->getMessage());
        }
    }

    public function testTheFallbackIsMadeOnlyWhenAnotherChannelNeedsIt(): void
    {
        $this->app->make(BroadcastManager::class)->extend('broken', fn (): never => throw new RuntimeException('Not configured.'));
        $this->app->make('config')->set('broadcasting.connections.broken', ['driver' => 'broken']);
        $this->fallBackTo('broken');
        $stream = StreamId::random();

        Broadcast::on(new StreamChannel($stream))->as('stream_end')->with([])->sendNow();

        $this->assertSame(Outcome::End, $this->server->stream($stream)->closedWith);
    }

    private function fallBackTo(?string $connection): void
    {
        $this->app->make('config')->set('iq-stream.fallback', $connection);
        $this->app->make(BroadcastManager::class)->purge('iq-stream');
    }
}
