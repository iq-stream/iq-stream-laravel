<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Broadcast;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\IQClient;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\TestCase;
use IQStream\StreamId;

/**
 * The `iq-stream` connection as the app's default, for everything that is not a stream: the channels, rules and
 * authorization the app had before go to the fallback connection, and no stream is opened for them.
 */
final class BroadcastingTest extends TestCase
{
    /**
     * @throws BindingResolutionException
     */
    public function testAnEventOnAnotherChannelGoesToTheFallbackAndOpensNoStream(): void
    {
        $this->fallBackTo('recording');

        Broadcast::on(new PrivateChannel('orders.1'))->as('order_shipped')->with(['id' => 1])->sendNow();

        $this->assertCount(1, $this->fallback->broadcasts);
        $this->assertSame(['private-orders.1'], $this->fallback->broadcasts[0]['channels']);
        $this->assertSame('order_shipped', $this->fallback->broadcasts[0]['event']);
        $this->assertSame(1, $this->fallback->broadcasts[0]['payload']['id']);
        $this->assertFalse($this->app->resolved(IQClient::class), 'No stream needs the IQ-Stream client.');
        $this->assertSame([], $this->publishers()->open());
    }

    /**
     * @throws BindingResolutionException
     */
    public function testChannelRulesAndAuthorizationBelongToTheFallback(): void
    {
        $this->fallBackTo('recording');
        $request = Request::create('/broadcasting/auth', 'POST');

        Broadcast::channel('orders.{id}', static fn (): bool => true);

        $this->assertArrayHasKey('orders.{id}', $this->fallback->getChannels()->all());
        $this->assertSame('authorized by the fallback', Broadcast::auth($request));
        $this->assertSame([$request], $this->fallback->authorized);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testWithoutAFallbackOtherChannelsAreDropped(): void
    {
        $this->fallBackTo(null);

        Broadcast::channel('orders.{id}', static fn (): bool => true);
        Broadcast::on(new PrivateChannel('orders.1'))->as('order_shipped')->with(['id' => 1])->sendNow();

        $this->assertSame([], $this->fallback->broadcasts);
        $this->assertFalse($this->app->resolved(IQClient::class));
    }

    /**
     * @throws BindingResolutionException
     */
    public function testTheFallbackCannotBeAnIQStreamConnection(): void
    {
        $this->fallBackTo('iq-stream');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The IQ-Stream fallback [iq-stream] is an IQ-Stream connection');

        Broadcast::on(new Channel('news'))->as('headline')->with([])->sendNow();
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAChannelNamedAsAStreamWithAnInvalidIdIsNotPublished(): void
    {
        $this->expectException(BroadcastException::class);
        $this->expectExceptionMessage('Invalid stream id');

        $this->app->make(BroadcastManager::class)->connection('iq-stream')
            ->broadcast([new Channel('iq-stream.not a stream id')], 'text_delta', ['delta' => 'Hi']);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAnAppThatBroadcastsNothingOnAStreamNeedsNoIQStreamSettings(): void
    {
        $this->fallBackTo('recording');
        $this->app->make('config')->set('iq-stream.url', null);

        Broadcast::on(new Channel('news'))->as('headline')->with([])->sendNow();
        $this->app->terminate();

        $this->assertCount(1, $this->fallback->broadcasts);
    }

    /**
     * @throws BindingResolutionException
     */
    public function testAStreamWithoutIQStreamSettingsSaysWhatIsMissing(): void
    {
        $this->app->make('config')->set('iq-stream.url', null);

        try {
            Broadcast::on(new StreamChannel(StreamId::random()))->as('stream_start')->with([])->sendNow();
            $this->fail('The event should not have been published.');
        } catch (BroadcastException $failure) {
            $this->assertStringContainsString('Set IQ_STREAM_URL', $failure->getMessage());
        }
    }
}
