<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\RouteProvider;

/**
 * A route together with the changed properties that led to it. A route provider yields it instead of a bare
 * `PurgeRoute`, which stands for every changed property.
 */
final class PurgeRouteMatch
{
    /**
     * @param list<string> $properties
     */
    public function __construct(
        public readonly PurgeRoute $route,
        public readonly array $properties,
    ) {
    }
}
