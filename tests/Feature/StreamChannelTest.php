<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Feature;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\PrivateChannel;
use IQStream\Exceptions\InvalidArgumentException;
use IQStream\Laravel\Facades\IQStream;
use IQStream\Laravel\StreamChannel;
use IQStream\Laravel\Tests\TestCase;
use IQStream\StreamId;

use function serialize;
use function unserialize;

/**
 * The channel of one answer, made from its ticket.
 */
final class StreamChannelTest extends TestCase
{
    public function testItIsMadeFromATicketAStreamIdOrAnId(): void
    {
        $ticket = IQStream::ticket();
        $name = "iq-stream.{$ticket->streamId}";

        $this->assertSame($name, (new StreamChannel($ticket))->name);
        $this->assertSame($name, (new StreamChannel($ticket->streamId))->name);
        $this->assertSame($name, (new StreamChannel($ticket->streamId->value))->name);
    }

    public function testItLeadsToItsStream(): void
    {
        $stream = StreamId::random();

        $this->assertTrue($stream->equals(StreamChannel::streamOf(new StreamChannel($stream))));
        $this->assertTrue($stream->equals(StreamChannel::streamOf("iq-stream.{$stream}")));
    }

    public function testOtherChannelsLeadToNoStream(): void
    {
        $this->assertNull(StreamChannel::streamOf(new Channel('news')));
        $this->assertNull(StreamChannel::streamOf(new PrivateChannel('iq-stream.abcdefghijklmnop')));
        $this->assertNull(StreamChannel::streamOf('orders.1'));
    }

    public function testAnInvalidIdIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new StreamChannel('not a stream id');
    }

    public function testItGoesThroughTheQueueAsItIs(): void
    {
        $channel = new StreamChannel(StreamId::random());

        $this->assertEquals($channel, unserialize(serialize($channel)));
    }
}
