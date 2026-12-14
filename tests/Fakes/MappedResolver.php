<?php

namespace AmirGaberDev\BugHub\Tests\Fakes;

/** A resolver that tells its account map, as the hub's setup card writes Accounts.php. */
class MappedResolver extends FakeResolver
{
    public function map(): array
    {
        return ['company' => FakeResolver::class, 'driver' => '\\App\\Models\\Nowhere'];
    }
}
