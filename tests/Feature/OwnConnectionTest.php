<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Broadcast;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\TestCase;
use IQStream\Outcome;
use IQStream\StreamId;

/**
 * An app that defines the `iq-stream` connection in its own `config/broadcasting.php`, with its fallback there.
 */
final class OwnConnectionTest extends TestCase
{
    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app->make('config')->set('broadcasting.connections.iq-stream', ['driver' => 'iq-stream', 'fallback' => 'recording']);
        $app->make('config')->set('iq-stream.fallback', null);
    }

    public function testTheAppsOwnConnectionIsKeptWithItsFallback(): void
    {
        $stream = StreamId::random();

        Broadcast::on([new StreamChannel($stream), new Channel('news')])->as('stream_end')->with(['type' => 'stream_end'])->sendNow();

        $this->assertSame(['driver' => 'iq-stream', 'fallback' => 'recording'], $this->app->make('config')->get('broadcasting.connections.iq-stream'));
        $this->assertSame(Outcome::End, $this->server->stream($stream)->closedWith);
        $this->assertSame(['news'], $this->fallback->broadcasts[0]['channels']);
    }
}
