<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Integration;

use IQStream\Credentials;
use IQStream\IQClient;
use IQStream\Laravel\Tests\Support\DockerUnavailable;
use IQStream\Laravel\Tests\Support\RecordedRequest;
use IQStream\Laravel\Tests\Support\RecordingTransport;
use IQStream\Laravel\Tests\Support\Subscriber;
use IQStream\Laravel\Tests\Support\TestServers;
use IQStream\Laravel\Tests\TestCase;
use IQStream\PublisherOptions;
use IQStream\ServerUrl;
use IQStream\StreamId;
use IQStream\Ticket;

use function array_column;
use function getenv;
use function implode;
use function json_decode;

/**
 * Tests against the real server, started from its Docker image (see TestServers), with the app's client bound to
 * it. They are skipped where Docker is not running, unless IQ_STREAM_TEST_REQUIRED is 1, as in CI; any other
 * failure to start the server fails them.
 */
abstract class ServerTestCase extends TestCase
{
    protected ServerUrl $server;

    protected IQClient $client;

    protected RecordingTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->server = TestServers::default();
        } catch (DockerUnavailable $unavailable) {
            if (getenv('IQ_STREAM_TEST_REQUIRED') === '1') {
                throw $unavailable;
            }
            $this->markTestSkipped($unavailable->getMessage());
        }

        [$this->client, $this->transport] = $this->clientWith(TestServers::APP_SECRET);
        $this->app->instance(IQClient::class, $this->client);
    }

    /**
     * A client of the server with the given secret, and the transport that notes its requests.
     *
     * @return array{IQClient, RecordingTransport}
     */
    protected function clientWith(string $secret): array
    {
        $transport = new RecordingTransport($this->server);
        $client = new IQClient(
            $this->server,
            new Credentials(TestServers::APP_KEY, $secret),
            options: new PublisherOptions(minOpen: 0),
            transport: $transport,
        );

        return [$client, $transport];
    }

    /**
     * A browser that subscribed with the ticket, before the answer starts.
     */
    protected function browser(Ticket $ticket): Subscriber
    {
        return Subscriber::connect($this->client->url, $ticket->streamId, $ticket->token);
    }

    /**
     * The names of the events a browser received, in order.
     *
     * @param list<array{event: string, data: string}> $events
     *
     * @return list<string>
     */
    protected static function names(array $events): array
    {
        return array_column($events, 'event');
    }

    /**
     * The text of the answer a browser received: its text_delta events together.
     *
     * @param list<array{event: string, data: string}> $events
     */
    protected static function text(array $events): string
    {
        $text = [];
        foreach ($events as $event) {
            if ($event['event'] === 'text_delta') {
                $text[] = json_decode($event['data'], true)['delta'];
            }
        }

        return implode('', $text);
    }

    /** The whole answer went through one request, whose body was ended after its close line. */
    protected function assertOneRequestEnded(StreamId $stream): void
    {
        $requests = $this->transport->requests($stream);
        $this->assertCount(1, $requests, 'The whole answer goes through one request.');
        $this->assertTrue($requests[0]->ended, 'The request is ended after the close line.');
        $this->assertFalse($requests[0]->destroyed, 'The request is ended, not dropped.');
    }

    /** The stream's request is open: its answer has not ended yet. */
    protected function assertRequestOpen(StreamId $stream): void
    {
        $requests = $this->transport->requests($stream);
        $this->assertCount(1, $requests);
        $this->assertInstanceOf(RecordedRequest::class, $requests[0]);
        $this->assertFalse($requests[0]->ended, 'The request is still open.');
    }
}
