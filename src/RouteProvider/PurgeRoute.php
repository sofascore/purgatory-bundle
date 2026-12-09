<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\RouteProvider;

final class PurgeRoute
{
    /**
     * @param array<string, ?scalar>  $params
     * @param array<array-key, mixed> $context
     * @param ?list<string>           $properties the changed properties that led to this route, null stands for all of them
     */
    public function __construct(
        public readonly string $name,
        public readonly array $params,
        public readonly array $context = [],
        public readonly ?array $properties = null,
    ) {
    }

    /**
     * A route serialized before `context` or `properties` existed, e.g. in a queued purge message, has no value for the
     * ones that didn't exist yet.
     *
     * @param array{name: string, params: array<string, ?scalar>, context?: array<array-key, mixed>, properties?: ?list<string>} $data
     */
    public function __unserialize(array $data): void
    {
        $this->name = $data['name'];
        $this->params = $data['params'];
        $this->context = $data['context'] ?? [];
        $this->properties = $data['properties'] ?? null;
    }
}
