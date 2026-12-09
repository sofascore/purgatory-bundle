<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Purger;

use Sofascore\PurgatoryBundle\Listener\Enum\Action;

final class PurgeSource
{
    /**
     * @param class-string $class
     * @param list<string> $properties the changed properties that led to the purge
     */
    public function __construct(
        public readonly string $class,
        public readonly Action $action,
        public readonly array $properties = [],
    ) {
    }
}
