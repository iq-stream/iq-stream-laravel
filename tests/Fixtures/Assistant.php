<?php

declare(strict_types=1);

namespace IQStream\Laravel\Tests\Fixtures;

use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;

/** An agent of the Laravel AI SDK, as an app has them. Its answers are faked with Assistant::fake(). */
final class Assistant implements Agent
{
    use Promptable;

    public function instructions(): string
    {
        return 'You are a helpful assistant.';
    }
}
