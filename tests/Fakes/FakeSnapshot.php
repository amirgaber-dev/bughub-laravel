<?php

namespace AmirGaberDev\BugHub\Tests\Fakes;

use AmirGaberDev\BugHub\Contracts\ContextProvider;
use AmirGaberDev\BugHub\Support\EnrichContext;

class FakeSnapshot implements ContextProvider
{
    public function name(): string
    {
        return 'trip';
    }

    public function provide(EnrichContext $context): ?array
    {
        if (! $context->reporter) {
            return null;
        }
        $context->addLogId('trip', 4242);

        return ['id' => 4242, 'status' => 'started', 'password' => 'leak-me'];
    }
}
