<?php

declare(strict_types=1);

namespace IQStream\Laravel;

use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\Broadcasters\NullBroadcaster;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Events\WorkerStopping;
use Illuminate\Support\ServiceProvider;
use IQStream\Credentials;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\IQClient;
use IQStream\PublisherOptions;
use IQStream\Transport\TlsOptions;

use function is_numeric;
use function is_string;

/**
 * Makes the app's IQ-Stream client from `config/iq-stream.php`, and adds the `iq-stream` broadcast connection.
 */
final class IQStreamServiceProvider extends ServiceProvider
{
    /**
     * @throws BindingResolutionException
     */
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/iq-stream.php', 'iq-stream');

        $config = $this->app->make('config');
        if (!$config->has('broadcasting.connections.iq-stream')) {
            $config->set('broadcasting.connections.iq-stream', ['driver' => 'iq-stream']);
        }

        $this->app->singleton(IQClient::class, static fn (Application $app): IQClient => self::client($app));

        $this->app->singleton(Publishers::class, static fn (Application $app): Publishers => new Publishers(
            static fn (): IQClient => $app->make(IQClient::class),
        ));
    }

    /**
     * @throws BindingResolutionException
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/iq-stream.php' => $this->app->configPath('iq-stream.php')], 'iq-stream-config');
        }

        $this->callAfterResolving(BroadcastManager::class, static function (BroadcastManager $manager): void {
            // A method, not an anonymous function: the manager would bind that to itself, out of this class.
            $manager->extend('iq-stream', self::broadcaster(...));
        });

        // An answer that never reached its last event, because the code that ran the agent threw, has its stream
        // closed with `fail` once the job, the request or the command is over, rather than at the server's timeout.
        $this->app->make('events')->listen([Looping::class, WorkerStopping::class], function (): void {
            self::closeOpenStreams($this->app);
        });
        $this->app->terminating(static function (Application $app): void {
            self::closeOpenStreams($app);
        });
    }

    /**
     * @throws BindingResolutionException
     */
    private static function client(Application $app): IQClient
    {
        /** @var array<string, mixed> $config */
        $config = $app->make('config')->get('iq-stream', []);

        $url = self::filled($config['url'] ?? null);
        if ($url === null) {
            throw new InvalidArgumentException('Set IQ_STREAM_URL to the address your backend reaches the IQ-Stream server on.');
        }

        $minOpen = $config['min_open'] ?? null;

        return new IQClient(
            $url,
            new Credentials(self::filled($config['app_key'] ?? null) ?? '', self::filled($config['app_secret'] ?? null) ?? ''),
            self::filled($config['public_url'] ?? null),
            new PublisherOptions(minOpen: is_numeric($minOpen) ? (float) $minOpen : 3.0),
            new TlsOptions(caFile: self::filled($config['ca_file'] ?? null)),
        );
    }

    /**
     * @param array<string, mixed> $config the connection's entry in `config/broadcasting.php`
     * @throws BindingResolutionException
     */
    private static function broadcaster(Application $app, array $config): IQStreamBroadcaster
    {
        $fallback = $config['fallback'] ?? $app->make('config')->get('iq-stream.fallback');

        return new IQStreamBroadcaster(
            $app->make(Publishers::class),
            static fn (): Broadcaster => self::fallback($app, $fallback),
        );
    }

    /**
     * @throws BindingResolutionException
     */
    private static function fallback(Application $app, mixed $connection): Broadcaster
    {
        $name = self::filled($connection);

        if ($name === null) {
            return new NullBroadcaster();
        }

        if ($app->make('config')->get("broadcasting.connections.{$name}.driver") === 'iq-stream') {
            throw new InvalidArgumentException(
                "The IQ-Stream fallback [{$name}] is an IQ-Stream connection: name the one that keeps your other channels, such as reverb.",
            );
        }

        return $app->make(BroadcastManager::class)->connection($name);
    }

    /**
     * @throws BindingResolutionException
     */
    private static function closeOpenStreams(Application $app): void
    {
        if ($app->resolved(Publishers::class)) {
            $app->make(Publishers::class)->closeAll();
        }
    }

    private static function filled(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
