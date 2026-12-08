<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use IQStream\Laravel\IQStreamServiceProvider;
use IQStream\Laravel\Publishers;
use IQStream\Laravel\Tests\Support\RecordingBroadcaster;
use Laravel\Ai\AiServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * An app with the Laravel AI SDK and this package, whose default broadcast connection is `iq-stream`, as the
 * README sets it up. Its other broadcast connection, `recording`, is a RecordingBroadcaster.
 */
abstract class TestCase extends Orchestra
{
    public const APP_KEY = 'demo-app';

    public const string APP_SECRET = 'test-app-secret-0123456789abcdef0123';

    protected RecordingBroadcaster $fallback;

    protected function getPackageProviders($app): array
    {
        return [AiServiceProvider::class, IQStreamServiceProvider::class];
    }

    /**
     * @param Application $app
     * @throws BindingResolutionException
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

        // A local, not $this: the manager binds the creator to itself.
        $fallback = $this->fallback = new RecordingBroadcaster();
        $this->app->make(BroadcastManager::class)->extend('recording', fn (): RecordingBroadcaster => $fallback);
    }

    /**
     * The streams this process holds open.
     *
     * @throws BindingResolutionException
     */
    protected function publishers(): Publishers
    {
        return $this->app->make(Publishers::class);
    }

    /**
     * Names the connection that keeps the channels that are not streams, as IQ_STREAM_BROADCAST_FALLBACK does.
     *
     * @throws BindingResolutionException
     */
    protected function fallBackTo(?string $connection): void
    {
        $this->app->make('config')->set('iq-stream.fallback', $connection);
        $this->app->make(BroadcastManager::class)->purge('iq-stream');
    }
}
