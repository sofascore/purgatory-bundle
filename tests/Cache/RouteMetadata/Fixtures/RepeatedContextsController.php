<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\Cache\RouteMetadata\Fixtures;

use Sofascore\PurgatoryBundle\Attribute\PurgeOn;

#[PurgeReason('comment')]
#[PurgePriority('low')]
#[PurgeReason('rating')]
class RepeatedContextsController
{
    #[PurgeOn('foo')]
    public function fooAction(): void
    {
    }
}
