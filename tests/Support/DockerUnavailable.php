<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Support;

use RuntimeException;

/** There is no Docker to start a server with: the tests against the real server are skipped, rather than failed. */
final class DockerUnavailable extends RuntimeException
{
}
