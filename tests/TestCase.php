<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Foundation\Application;
use IQStream\Credentials;
use IQStream\IQClient;
use IQStream\Laravel\IQStreamServiceProvider;
use IQStream\Laravel\Publishers;
use IQStream\Laravel\Tests\Support\MemoryServer;
use IQStream\Laravel\Tests\Support\RecordingBroadcaster;
use IQStream\PublisherOptions;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * An app with the Laravel AI SDK and this package, whose default broadcast connection is `iq-stream`, as the
 * README sets it up. Its IQ-Stream server is a MemoryServer, and its other connection a RecordingBroadcaster.
 */
abstract class TestCase extends Orchestra
{
    public const APP_KEY = 'demo-app';

    public const APP_SECRET = 'test-app-secret-0123456789abcdef0123';

    protected MemoryServer $server;

    protected RecordingBroadcaster $fallback;

    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, IQStreamServiceProvider::class];
    }

    /**
     * @param Application $app
     */
    protected function defineEnvironment($app): void
    {
        $config = $app->make('config');
        $config->set('broadcasting.default', 'iq-stream');
        $config->set('broadcasting.connections.recording', ['driver' => 'recording']);
        $config->set('queue.default', 'sync');
        $config->set('iq-stream.url', 'http://iq-stream.test');
        $config->set('iq-stream.app_key', self::APP_KEY);
        $config->set('iq-stream.app_secret', self::APP_SECRET);
        $config->set('iq-stream.min_open', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = new MemoryServer();
        $this->app->instance(IQClient::class, new IQClient(
            'http://iq-stream.test',
            new Credentials(self::APP_KEY, self::APP_SECRET),
            options: new PublisherOptions(minOpen: 0),
            transport: $this->server,
        ));

        // A local, not $this: the manager binds the creator to itself.
        $fallback = $this->fallback = new RecordingBroadcaster();
        $this->app->make(BroadcastManager::class)->extend('recording', fn (): RecordingBroadcaster => $fallback);
    }

    /** The streams this process holds open. */
    protected function publishers(): Publishers
    {
        return $this->app->make(Publishers::class);
    }
}
