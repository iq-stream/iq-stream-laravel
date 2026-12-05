<?php

declare(strict_types=1);

namespace IQStream\Laravel\Facades;

use Illuminate\Support\Facades\Facade;
use IQStream\IQClient;

/**
 * The IQ-Stream client of the app, configured by `config/iq-stream.php`.
 *
 * @method static \IQStream\Ticket ticket(?\IQStream\StreamId $stream = null, int $ttl = 3600)
 * @method static string token(\IQStream\Scope $scope, \IQStream\StreamId $stream, int $ttl = 3600)
 * @method static \IQStream\Publisher publisher(\IQStream\StreamId $stream)
 * @method static \IQStream\PublishResult publish(\IQStream\StreamId $stream, iterable<string|\IQStream\Frame> $frames)
 * @method static \IQStream\PublishResult reserve(\IQStream\StreamId $stream)
 * @method static \IQStream\PublishResult closeStream(\IQStream\StreamId $stream, \IQStream\Outcome $outcome = \IQStream\Outcome::Fail)
 *
 * @see IQClient
 */
final class IQStream extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return IQClient::class;
    }
}
