<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use IQStream\ServerUrl;
use RuntimeException;

use function file_get_contents;
use function getenv;
use function is_resource;
use function preg_match;
use function proc_close;
use function proc_open;
use function register_shutdown_function;
use function stream_context_create;
use function stream_get_contents;
use function trim;
use function usleep;

/**
 * The real server the tests publish to, started from the server's Docker image: the one IQ_STREAM_TEST_URL
 * names, else a container of its own on a free port, removed when the tests end.
 *
 *   IQ_STREAM_TEST_IMAGE        the image (default ghcr.io/neuron-core/iq-stream:1)
 *   IQ_STREAM_TEST_URL          a running server with the default settings, instead of a container
 *   IQ_STREAM_TEST_DOCKER_HOST  where the container's port is reached (default 127.0.0.1): host.docker.internal
 *                               when the tests themselves run in a container, as in Sail or a devcontainer
 *   IQ_STREAM_TEST_REQUIRED     set to 1, as CI does, a missing Docker fails the tests instead of skipping them
 */
final class TestServers
{
    public const APP_KEY = 'demo-app';

    public const APP_SECRET = 'test-app-secret-0123456789abcdef0123';

    /** The image CI tests against: the latest 1.x release. */
    private const IMAGE = 'ghcr.io/neuron-core/iq-stream:1';

    private static ServerUrl|RuntimeException|null $server = null;

    /** @var list<string> */
    private static array $containers = [];

    /**
     * A server with the default settings: the same one every time it is asked for, or the same failure.
     *
     * @throws DockerUnavailable where there is no Docker
     */
    public static function default(): ServerUrl
    {
        if (self::$server === null) {
            try {
                self::$server = self::find();
            } catch (RuntimeException $failure) {
                self::$server = $failure;
            }
        }

        if (self::$server instanceof RuntimeException) {
            throw self::$server;
        }

        return self::$server;
    }

    private static function find(): ServerUrl
    {
        $url = getenv('IQ_STREAM_TEST_URL');
        if ($url === false || $url === '') {
            return self::start();
        }

        $server = ServerUrl::parse($url);
        if (!self::healthy($server)) {
            throw new RuntimeException("IQ_STREAM_TEST_URL names {$server}, which does not answer /healthz.");
        }

        return $server;
    }

    private static function start(): ServerUrl
    {
        try {
            self::docker(['docker', 'info', '--format', '{{.ServerVersion}}'], 'info');
        } catch (DockerUnavailable $unavailable) {
            throw $unavailable;
        } catch (RuntimeException $notRunning) {
            throw new DockerUnavailable('Docker is installed, but not running: ' . $notRunning->getMessage(), 0, $notRunning);
        }

        $image = getenv('IQ_STREAM_TEST_IMAGE');
        $container = self::docker([
            'docker', 'run', '-d', '--rm', '--label', 'iq-stream-laravel-test', '-p', '127.0.0.1::8080',
            '-e', 'APP_KEY=' . self::APP_KEY,
            '-e', 'APP_SECRET=' . self::APP_SECRET,
            $image === false || $image === '' ? self::IMAGE : $image,
        ], 'run');

        if (self::$containers === []) {
            register_shutdown_function(static function (): void {
                try {
                    self::docker(['docker', 'rm', '-f', ...self::$containers], 'rm');
                } catch (RuntimeException) {
                    // Labelled iq-stream-laravel-test, a container left behind is easy to find.
                }
            });
        }
        self::$containers[] = $container;

        $address = self::docker(['docker', 'port', $container, '8080/tcp'], 'port');
        if (preg_match('/^127\.0\.0\.1:(\d+)$/m', $address, $match) !== 1) {
            throw new RuntimeException("docker port gave no local address: {$address}");
        }
        $host = getenv('IQ_STREAM_TEST_DOCKER_HOST');
        $host = $host === false || $host === '' ? '127.0.0.1' : $host;
        $server = ServerUrl::parse("http://{$host}:{$match[1]}");

        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (self::healthy($server)) {
                return $server;
            }
            usleep(200_000);
        }

        throw new RuntimeException("The server in container {$container} never answered /healthz.");
    }

    private static function healthy(ServerUrl $server): bool
    {
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);

        return @file_get_contents("{$server}/healthz", false, $context) === '{"status":"ok"}';
    }

    /**
     * Runs a docker command and returns its output. Its error says what Docker said, never the command line,
     * which carries the app secret.
     *
     * @param list<string> $command
     */
    private static function docker(array $command, string $what): string
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new DockerUnavailable('Docker is needed to start the server these tests run against.');
        }
        $output = trim((string) stream_get_contents($pipes[1]));
        $error = trim((string) stream_get_contents($pipes[2]));
        $status = proc_close($process);
        if ($status === 127) {
            throw new DockerUnavailable('Docker is needed to start the server these tests run against.');
        }
        if ($status !== 0) {
            throw new RuntimeException("docker {$what} failed: " . ($error !== '' ? $error : 'is Docker installed and running?'));
        }

        return $output;
    }
}
