<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\RouteProvider;

use Doctrine\ORM\PersistentCollection;
use Psr\Container\ContainerInterface;
use Sofascore\PurgatoryBundle\Cache\Configuration\Configuration;
use Sofascore\PurgatoryBundle\Cache\Configuration\ConfigurationLoaderInterface;
use Sofascore\PurgatoryBundle\Cache\Configuration\Subscriptions;
use Sofascore\PurgatoryBundle\Exception\InvalidIfExpressionResultException;
use Sofascore\PurgatoryBundle\Exception\LogicException;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\ValuesResolverInterface;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

/**
 * @internal
 *
 * @implements RouteProviderInterface<object>
 */
abstract class AbstractEntityRouteProvider implements RouteProviderInterface
{
    /**
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $entityChangeSet
     *
     * @return array<int, string>
     */
    abstract protected function getChangedProperties(object $entity, array $entityChangeSet): array;

    private ?Configuration $configuration = null;
    /** @var array<non-empty-string, array<int, \Closure>> */
    private array $closures = [];
    /**
     * The configuration doesn't change once loaded, so a subscription is hashed once per key it is registered under.
     *
     * @var array<non-empty-string, array<int, string>>
     */
    private array $subscriptionIds = [];

    public function __construct(
        private readonly ConfigurationLoaderInterface $configurationLoader,
        private readonly ?ExpressionLanguage $expressionLanguage,
        private readonly ContainerInterface $routeParamValueResolverLocator,
        protected readonly PurgatoryPropertyAccessor $propertyAccessor,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    final public function provideRoutesFor(Action $action, object $entity, array $entityChangeSet): iterable
    {
        $class = $entity::class;
        $properties = $this->getChangedProperties($entity, $entityChangeSet);
        $matches = [];

        do {
            if (null !== $subscriptions = $this->getSubscriptions(key: $class)) {
                $this->matchSubscriptions($subscriptions, null, $matches);
            }

            foreach ($properties as $property) {
                if (null === $subscriptions = $this->getSubscriptions(key: $class.'::'.$property)) {
                    continue;
                }

                $this->matchSubscriptions($subscriptions, $property, $matches);
            }
        } while (false !== $class = get_parent_class($class));

        yield from $this->processValidSubscriptions($matches, $entityChangeSet, $entity, $action);
    }

    /**
     * A subscription is registered under every property it targets, and the same one can also be configured for a
     * parent class, so it is matched once per entity change, together with every changed property it targets.
     *
     * @param ?string                                                        $property null for the subscriptions without a target
     * @param array<string, array{Subscriptions, int, ?array<string, true>}> $matches  the targeted properties are null when a
     *                                                                                 subscription watches the whole entity
     */
    private function matchSubscriptions(Subscriptions $subscriptions, ?string $property, array &$matches): void
    {
        foreach ($subscriptions as $index => $subscription) {
            $subscriptionId = $this->subscriptionIds[$subscriptions->key()][$index] ??= self::createSubscriptionId($subscription);

            if (!isset($matches[$subscriptionId])) {
                $matches[$subscriptionId] = [$subscriptions, $index, null === $property ? null : [$property => true]];
            } elseif (null === $property) {
                $matches[$subscriptionId][2] = null;
            } elseif (null !== $matches[$subscriptionId][2]) {
                $matches[$subscriptionId][2][$property] = true;
            }
        }
    }

    /**
     * @param array<string, array{Subscriptions, int, ?array<string, true>}>             $matches
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $entityChangeSet
     *
     * @return iterable<int, PurgeRouteMatch>
     */
    private function processValidSubscriptions(array $matches, array $entityChangeSet, object $entity, Action $action): iterable
    {
        foreach ($matches as [$subscriptions, $index, $targetedProperties]) {
            $subscription = $subscriptions->toArray()[$index];

            if (isset($subscription['actions']) && !\in_array($action, $subscription['actions'], true)) {
                continue;
            }

            if (isset($subscription['if'])) {
                if (\is_array($subscription['if'])) {
                    // a callable array is a static method, anything else a serialized closure
                    $closure = \is_callable($subscription['if'])
                        ? $subscription['if'](...)
                        : $this->getIfClosure($subscriptions->key(), $index, $subscription['if']);
                    $subject = $entity;

                    if (isset($subscription['inversePropertyPath'])) {
                        // inverse subscription: navigate from the changed entity back to the entity
                        // the closure expects, a null relation means there is nothing to purge
                        $subject = $this->propertyAccessor->getValue($entity, $subscription['inversePropertyPath']);
                    }

                    $result = \is_object($subject) && $closure($subject);
                } else {
                    $result = $this->getExpressionLanguage()->evaluate($subscription['if'], ['obj' => $entity]);

                    if (!\is_bool($result)) {
                        throw new InvalidIfExpressionResultException($subscription['routeName'], $subscription['if'], $result);
                    }
                }

                if (!$result) {
                    continue;
                }
            }

            $routeParamConfigs = $subscription['routeParams'] ?? [];

            /** @var array<string, list<?scalar>> $routeParamValues */
            $routeParamValues = [];

            foreach ($routeParamConfigs as $param => $config) {
                /** @var ValuesResolverInterface<array<mixed>> $routeParamValueResolver */
                $routeParamValueResolver = $this->routeParamValueResolverLocator->get($config['type']);
                $routeParamValues[$param] = $routeParamValueResolver->resolve($config['values'], $entity);

                if (!($config['optional'] ?? false)) {
                    $routeParamValues[$param] = array_values(
                        array_filter(
                            $routeParamValues[$param],
                            static fn (mixed $value): bool => null !== $value,
                        ),
                    );
                }
            }

            // a subscription without a target watches the whole entity, and the change set of a removed entity is empty
            $changedProperties = array_keys(null === $targetedProperties ? $entityChangeSet : array_intersect_key($targetedProperties, $entityChangeSet));

            foreach ($this->processRouteParamValues($routeParamValues, $routeParamConfigs, $entityChangeSet) as $routeParams) {
                yield new PurgeRouteMatch(
                    route: new PurgeRoute(
                        name: $subscription['routeName'],
                        params: $routeParams,
                        context: $subscription['context'] ?? [],
                    ),
                    properties: $changedProperties,
                );
            }
        }
    }

    /**
     * @param array<string, list<?scalar>>                                               $routeParamValues
     * @param array<string, array{type: string, values: list<mixed>, optional?: true}>   $routeParamConfigs
     * @param array<string, array{mixed, mixed}|PersistentCollection<array-key, object>> $entityChangeSet
     *
     * @return list<array<string, ?scalar>>
     */
    protected function processRouteParamValues(array $routeParamValues, array $routeParamConfigs, array $entityChangeSet): array
    {
        if (array_any($routeParamValues, static fn (array $value): bool => [] === $value)) {
            return []; // skip entire subscription if a certain param value is missing
        }

        return $this->getCartesianProduct($routeParamValues);
    }

    /**
     * @param array<string, list<?scalar>> $input
     *
     * @return list<array<string, ?scalar>>
     */
    protected function getCartesianProduct(array $input): array
    {
        $input = array_filter($input);
        $result = [[]];

        foreach ($input as $key => $values) {
            $append = [];

            foreach ($result as $product) {
                foreach ($values as $item) {
                    $product[$key] = $item;
                    $append[] = $product;
                }
            }

            $result = $append;
        }

        return $result;
    }

    /**
     * Two different subscriptions with the same id would silently skip a purge.
     *
     * @param array<string, mixed> $subscription
     */
    private static function createSubscriptionId(array $subscription): string
    {
        return hash('xxh128', serialize($subscription));
    }

    /**
     * @param non-empty-string $key
     */
    private function getSubscriptions(string $key): ?Subscriptions
    {
        $this->configuration ??= $this->configurationLoader->load();

        return $this->configuration->has($key) ? $this->configuration->get($key) : null;
    }

    /**
     * @param non-empty-string $key
     * @param array<mixed>     $serializedClosure
     */
    private function getIfClosure(string $key, int $index, array $serializedClosure): \Closure
    {
        if (isset($this->closures[$key][$index])) {
            return $this->closures[$key][$index];
        }

        if (!($closure = deepclone_from_array($serializedClosure)) instanceof \Closure) {
            throw new LogicException(\sprintf('Expected the "if" condition for subscription "%s" to be a closure, got %s.', $key, get_debug_type($closure)));
        }

        return $this->closures[$key][$index] = $closure;
    }

    private function getExpressionLanguage(): ExpressionLanguage
    {
        return $this->expressionLanguage
            ?? throw new LogicException('You cannot use expressions because the Symfony ExpressionLanguage component is not installed. Try running "composer require symfony/expression-language".');
    }
}
