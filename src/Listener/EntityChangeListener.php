<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Listener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\Persistence\Event\LifecycleEventArgs;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\Purger\PurgeRequest;
use Sofascore\PurgatoryBundle\Purger\PurgerInterface;
use Sofascore\PurgatoryBundle\Purger\PurgeSource;
use Sofascore\PurgatoryBundle\RouteProvider\PurgeRouteMatch;
use Sofascore\PurgatoryBundle\RouteProvider\RouteProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

final class EntityChangeListener implements ResetInterface
{
    /** @var array<string, PurgeRequest> */
    private array $queuedPurgeRequests = [];
    /**
     * Equal changes share one instance, so a strict comparison finds duplicate sources.
     *
     * @var array<string, PurgeSource>
     */
    private array $sources = [];

    /**
     * @param iterable<RouteProviderInterface<object>> $routeProviders
     */
    public function __construct(
        private readonly iterable $routeProviders,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly PurgerInterface $purger,
        private readonly EntityChangePurgeSwitcherInterface $entityChangePurgeSwitcher,
    ) {
    }

    public function preRemove(PreRemoveEventArgs $eventArgs): void
    {
        $this->handleChanges($eventArgs, Action::Delete);
    }

    public function postPersist(PostPersistEventArgs $eventArgs): void
    {
        $this->handleChanges($eventArgs, Action::Create);
    }

    public function postUpdate(PostUpdateEventArgs $eventArgs): void
    {
        $this->handleChanges($eventArgs, Action::Update);
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        if (!$eventArgs->getObjectManager()->getConnection()->isTransactionActive()) {
            $this->process();
        }
    }

    public function process(): void
    {
        if (!$this->queuedPurgeRequests) {
            return;
        }

        $purgeRequests = array_values($this->queuedPurgeRequests);
        $this->reset();
        $this->purger->purge($purgeRequests);
    }

    public function reset(): void
    {
        $this->queuedPurgeRequests = [];
        $this->sources = [];
    }

    /**
     * @param LifecycleEventArgs<EntityManagerInterface> $eventArgs
     */
    private function handleChanges(LifecycleEventArgs $eventArgs, Action $action): void
    {
        if (!$this->entityChangePurgeSwitcher->isEnabled()) {
            return;
        }

        $entity = $eventArgs->getObject();
        $entityChangeSet = $eventArgs->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);

        foreach ($this->routeProviders as $routeProvider) {
            if (!$routeProvider->supports($action, $entity)) {
                continue;
            }

            foreach ($routeProvider->provideRoutesFor($action, $entity, $entityChangeSet) as $route) {
                if ($route instanceof PurgeRouteMatch) {
                    $properties = $route->properties;
                    $route = $route->route;
                } else {
                    $properties = array_keys($entityChangeSet);
                }

                $url = $this->urlGenerator->generate(
                    name: $route->name,
                    parameters: $route->params,
                    referenceType: UrlGeneratorInterface::ABSOLUTE_URL,
                );

                $source = $this->getSource($entity, $action, $properties);
                $queued = $this->queuedPurgeRequests[$url] ?? null;

                if (null === $queued) {
                    $this->queuedPurgeRequests[$url] = new PurgeRequest(
                        url: $url,
                        route: $route,
                        sources: [$source],
                    );

                    continue;
                }

                $hasContext = \in_array($route->context, $queued->contexts, true);
                $hasSource = \in_array($source, $queued->sources, true);

                if (!$hasContext || !$hasSource) {
                    $this->queuedPurgeRequests[$url] = new PurgeRequest(
                        url: $url,
                        route: $queued->route,
                        contexts: $hasContext ? $queued->contexts : [...$queued->contexts, $route->context],
                        sources: $hasSource ? $queued->sources : [...$queued->sources, $source],
                    );
                }
            }
        }
    }

    /**
     * @param list<string> $properties
     */
    private function getSource(object $entity, Action $action, array $properties): PurgeSource
    {
        // Doctrine appends the properties that a listener recomputes, so equal changes can list them in another order
        sort($properties);

        return $this->sources[$entity::class.':'.$action->value.':'.implode(',', $properties)]
            ??= new PurgeSource($entity::class, $action, $properties);
    }
}
