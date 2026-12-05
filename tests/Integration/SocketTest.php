<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Integration;

use IQStream\Credentials;
use IQStream\IQClient;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\Fixtures\Assistant;
use IQStream\Laravel\Tests\Fixtures\FailingAssistant;
use IQStream\Laravel\Tests\Support\FakeServer;
use IQStream\Laravel\Tests\TestCase;
use IQStream\PublisherOptions;
use RuntimeException;

use function array_map;
use function array_slice;
use function json_decode;

/**
 * The client's own socket transport against a server in another process: what an answer of an agent sends over
 * the network, from the request's head to the end of its body.
 */
final class SocketTest extends TestCase
{
    private FakeServer $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = FakeServer::start();
        $this->app->instance(IQClient::class, new IQClient(
            $this->fake->url(),
            new Credentials(self::APP_KEY, self::APP_SECRET),
            options: new PublisherOptions(minOpen: 0),
        ));
    }

    public function testAnAnswerOpensOneConnectionAndEndsItWithTheCloseLine(): void
    {
        Assistant::fake(['Hello from IQ-Stream']);
        $ticket = IQStream::ticket();

        (new Assistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));

        $connections = $this->fake->connections();
        $this->assertCount(1, $connections, 'The whole answer goes through one connection.');
        [$connection] = $connections;

        $this->assertStringStartsWith("POST /{$ticket->streamId} HTTP/1.1\r\n", $connection['head']);
        $this->assertStringContainsString("\r\nTransfer-Encoding: chunked", $connection['head']);
        $this->assertMatchesRegularExpression('/^Authorization: Bearer \S+\r$/m', $connection['head']);
        $this->assertStringNotContainsString($ticket->token, $connection['head'], "The browser's ticket cannot publish.");

        $this->assertSame(
            ['stream_start', 'text_start', 'text_delta', 'text_delta', 'text_delta', 'text_end', 'stream_end'],
            $this->events($connection['lines']),
        );
        $this->assertSame('{"close":"end"}', $connection['lines'][7]);
        $this->assertCount(8, $connection['lines'], 'Nothing is written after the close line.');
        $this->assertTrue($connection['ended'], 'The body ends after the close line.');
        $this->assertSame(200, $connection['status']);
    }

    public function testAnAnswerWhoseAgentFailsEndsItsConnectionWithACloseLineThatSaysFail(): void
    {
        $ticket = IQStream::ticket();

        try {
            (new FailingAssistant())->broadcastOnQueue('Say hello', new StreamChannel($ticket));
            $this->fail('The agent should have failed.');
        } catch (RuntimeException $failure) {
            $this->assertSame(FailingAssistant::ERROR, $failure->getMessage());
        }

        $connections = $this->fake->connections();
        $this->assertCount(1, $connections);
        [$connection] = $connections;
        $this->assertSame(['stream_start', 'text_start', 'text_delta', 'stream_failed'], $this->events($connection['lines']));
        $this->assertSame('{"close":"fail"}', $connection['lines'][4]);
        $this->assertTrue($connection['ended']);
        $this->assertSame(200, $connection['status']);
    }

    public function testAnAnswerCutShortIsEndedWithFailWhenTheRequestIsOver(): void
    {
        $ticket = IQStream::ticket();

        try {
            (new FailingAssistant())->broadcastNow('Say hello', new StreamChannel($ticket));
        } catch (RuntimeException) {
            // Broadcast in the request, a failure sends no last event.
        }
        $this->app->terminate();

        [$connection] = $this->fake->connections();
        $this->assertSame(['stream_start', 'text_start', 'text_delta'], $this->events($connection['lines']));
        $this->assertSame('{"close":"fail"}', $connection['lines'][3]);
        $this->assertTrue($connection['ended']);
    }

    /**
     * The event names of the frames among `$lines`, the close line left out.
     *
     * @param list<string> $lines
     *
     * @return list<?string>
     */
    private function events(array $lines): array
    {
        $frames = array_slice($lines, 0, -1);

        return array_map(static fn (string $line): ?string => json_decode($line, true)['event'] ?? null, $frames);
    }
}
