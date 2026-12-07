<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Purger;

use Sofascore\PurgatoryBundle\RouteProvider\PurgeRoute;

final class PurgeRequest
{
    /**
     * The `context` of every PurgeOn that led to this URL, without duplicates. An empty array stands for
     * a subscription without context.
     *
     * @var non-empty-list<array<array-key, mixed>>
     */
    public readonly array $contexts;

    /**
     * @param ?non-empty-list<array<array-key, mixed>> $contexts defaults to the context of the given route
     * @param list<PurgeSource>                        $sources  every change that led to this URL, without duplicates
     */
    public function __construct(
        public readonly string $url,
        public readonly PurgeRoute $route,
        ?array $contexts = null,
        public readonly array $sources = [],
    ) {
        if ([] === $contexts) {
            throw new \ValueError('The list must contain at least one context.');
        }

        $this->contexts = $contexts ?? [$route->context];
    }

    /**
     * A request serialized before `contexts` or `sources` existed, e.g. in a queued purge message, has no value for the
     * ones that didn't exist yet.
     *
     * @param array{url: string, route: PurgeRoute, contexts?: non-empty-list<array<array-key, mixed>>, sources?: list<PurgeSource>} $data
     */
    public function __unserialize(array $data): void
    {
        $this->url = $data['url'];
        $this->route = $data['route'];
        $this->contexts = $data['contexts'] ?? [$this->route->context];
        $this->sources = $data['sources'] ?? [];
    }
}
