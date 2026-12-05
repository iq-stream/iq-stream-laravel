<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Integration;

use IQStream\Credentials;
use IQStream\IQClient;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\Fixtures\Assistant;
use IQStream\Laravel\Tests\Fixtures\FailingAssistant;
use IQStream\Laravel\Tests\Support\DockerUnavailable;
use IQStream\Laravel\Tests\Support\Subscriber;
use IQStream\Laravel\Tests\Support\TestServers;
use IQStream\Laravel\Tests\TestCase;
use IQStream\PublisherOptions;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function array_column;
use function getenv;
use function json_decode;

/**
 * Against the real server, started from its Docker image: what a browser that subscribed with the ticket receives
 * of an agent's answer. Skipped where Docker is not running, unless IQ_STREAM_TEST_REQUIRED is 1; any other failure
 * to start the server fails them.
 */
#[Group('server')]
final class ServerTest extends TestCase
{
    private IQClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $server = TestServers::default();
        } catch (DockerUnavailable $unavailable) {
            if (getenv('IQ_STREAM_TEST_REQUIRED') === '1') {
                throw $unavailable;
            }
            $this->markTestSkipped($unavailable->getMessage());
        }

        $this->client = new IQClient(
            $server,
            new Credentials(TestServers::APP_KEY, TestServers::APP_SECRET),
            options: new PublisherOptions(minOpen: 0),
        );
        $this->app->instance(IQClient::class, $this->client);
    }

    public function testABrowserReceivesTheWholeAnswerAndItsEnd(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = $this->client->ticket();
        $browser = Subscriber::connect($this->client->url, $ticket->streamId, $ticket->token);

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $events = $browser->events();
        $this->assertSame(
            ['stream_start', 'text_start', 'text_delta', 'text_delta', 'text_delta', 'text_end', 'stream_end', 'iq:end'],
            array_column($events, 'event'),
        );
        $this->assertSame('{"lastEventId":7}', $events[7]['data']);
        $this->assertSame('Hello', json_decode($events[2]['data'], true)['delta']);
        $this->assertSame(' IQ-Stream', json_decode($events[4]['data'], true)['delta']);
    }

    public function testABrowserHearsAtOnceThatTheAgentFailed(): void
    {
        $ticket = $this->client->ticket();
        $browser = Subscriber::connect($this->client->url, $ticket->streamId, $ticket->token);

        try {
            (new FailingAssistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException $failure) {
            $this->assertSame(FailingAssistant::ERROR, $failure->getMessage());
        }

        $events = $browser->events();
        $this->assertSame(['stream_start', 'text_start', 'text_delta', 'stream_failed', 'iq:fail'], array_column($events, 'event'));
        $this->assertSame('{"reason":"publisher","lastEventId":4}', $events[4]['data']);
    }
}
