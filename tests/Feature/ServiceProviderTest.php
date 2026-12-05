<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Illuminate\Broadcasting\BroadcastManager;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\IQClient;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\IQStreamBroadcaster;
use IQStream\Laravel\Tests\TestCase;

use function str_starts_with;
use function unlink;

/**
 * The client and the connection the package adds to an app, from `config/iq-stream.php`.
 */
final class ServiceProviderTest extends TestCase
{
    public function testTheClientIsMadeFromTheConfiguration(): void
    {
        $this->app->forgetInstance(IQClient::class);
        $config = $this->app->make('config');
        $config->set('iq-stream.url', 'http://iq-stream.internal:8080');
        $config->set('iq-stream.public_url', 'https://eu.iq-stream.dev');

        $client = $this->app->make(IQClient::class);
        $ticket = $client->ticket();

        $this->assertSame('http://iq-stream.internal:8080', (string) $client->url);
        $this->assertTrue(str_starts_with($ticket->url, "https://eu.iq-stream.dev/{$ticket->streamId}?token="));
        $this->assertSame($client, $this->app->make(IQClient::class), 'One client for the app.');
    }

    public function testTheFacadeIsTheAppsClient(): void
    {
        $this->assertSame($this->app->make(IQClient::class), IQStream::getFacadeRoot());
    }

    public function testAClientWithoutAnAddressSaysWhichVariableToSet(): void
    {
        $this->app->forgetInstance(IQClient::class);
        $this->app->make('config')->set('iq-stream.url', null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Set IQ_STREAM_URL');

        $this->app->make(IQClient::class);
    }

    public function testAClientWithAShortSecretIsRefused(): void
    {
        $this->app->forgetInstance(IQClient::class);
        $this->app->make('config')->set('iq-stream.app_secret', 'too-short');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid app secret');

        $this->app->make(IQClient::class);
    }

    public function testTheIQStreamConnectionIsThereWithoutEditingBroadcastingConfig(): void
    {
        $this->assertSame(['driver' => 'iq-stream'], $this->app->make('config')->get('broadcasting.connections.iq-stream'));
        $this->assertInstanceOf(IQStreamBroadcaster::class, $this->app->make(BroadcastManager::class)->connection('iq-stream'));
        $this->assertInstanceOf(IQStreamBroadcaster::class, $this->app->make(BroadcastManager::class)->connection());
    }

    public function testTheConfigurationCanBePublished(): void
    {
        $this->artisan('vendor:publish', ['--tag' => 'iq-stream-config'])->assertSuccessful();

        $this->assertFileExists($this->app->configPath('iq-stream.php'));
        @unlink($this->app->configPath('iq-stream.php'));
    }
}
