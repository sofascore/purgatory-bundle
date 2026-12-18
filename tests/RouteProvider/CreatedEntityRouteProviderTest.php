<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\RouteProvider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\CompoundValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\EnumValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\PropertyValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\RawValues;
use Sofascore\PurgatoryBundle\Cache\Configuration\Configuration;
use Sofascore\PurgatoryBundle\Cache\Configuration\ConfigurationLoaderInterface;
use Sofascore\PurgatoryBundle\Exception\LogicException;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\CompoundValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\EnumValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\PropertyValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\RawValuesResolver;
use Sofascore\PurgatoryBundle\RouteProvider\AbstractEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\CreatedEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Sofascore\PurgatoryBundle\RouteProvider\PurgeRouteMatch;
use Sofascore\PurgatoryBundle\Tests\Fixtures\DummyChildEntity;
use Sofascore\PurgatoryBundle\Tests\Fixtures\DummyParentEntity;
use Sofascore\PurgatoryBundle\Tests\Fixtures\DummyStringEnum;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\PropertyAccess\PropertyAccess;

#[CoversClass(AbstractEntityRouteProvider::class)]
#[CoversClass(CreatedEntityRouteProvider::class)]
final class CreatedEntityRouteProviderTest extends TestCase
{
    public function testProvideRoutesToPurgeWithoutIf(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'routeParams' => [],
                    'if' => null,
                ],
            ],
            'stdClass::foo' => [
                [
                    'routeName' => 'bar_route',
                    'routeParams' => [],
                    'if' => null,
                ],
                [
                    'routeName' => 'baz_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['foo', 'bar'],
                        ],
                        'param2' => [
                            'type' => PropertyValues::type(),
                            'values' => ['baz'],
                        ],
                    ],
                    'if' => null,
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 1;
        $entity->bar = 2;
        $entity->baz = 3;

        self::assertTrue($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: $entity,
            entityChangeSet: [
                'foo' => [null, null],
                'bar' => [null, null],
                'baz' => [null, null],
            ],
        )];

        self::assertCount(4, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRouteMatch::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo', 'bar', 'baz']], self::toArray($routes[0]));
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']], self::toArray($routes[1]));
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 1, 'param2' => 3], 'context' => [], 'properties' => ['foo']], self::toArray($routes[2]));
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 2, 'param2' => 3], 'context' => [], 'properties' => ['foo']], self::toArray($routes[3]));
    }

    public function testSubscriptionTargetingSeveralChangedPropertiesIsProcessedOnce(): void
    {
        $subscription = [
            'routeName' => 'foo_route',
            'routeParams' => [
                'param' => [
                    'type' => PropertyValues::type(),
                    'values' => ['baz'],
                ],
            ],
        ];

        $routeProvider = $this->createRouteProvider([
            'stdClass::foo' => [$subscription],
            'stdClass::bar' => [
                $subscription,
                [
                    'routeName' => 'bar_route',
                    'routeParams' => [],
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 1;
        $entity->bar = 2;
        $entity->baz = 3;

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: $entity,
            entityChangeSet: [
                'foo' => [null, 1],
                'bar' => [null, 2],
            ],
        )];

        self::assertCount(2, $routes);
        self::assertSame(['name' => 'foo_route', 'params' => ['param' => 3], 'context' => [], 'properties' => ['foo', 'bar']], self::toArray($routes[0]));
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['bar']], self::toArray($routes[1]));
    }

    public function testSubscriptionRegisteredForParentAndChildClassIsProcessedOnce(): void
    {
        $subscription = [
            'routeName' => 'foo_route',
            'routeParams' => [
                'param' => [
                    'type' => PropertyValues::type(),
                    'values' => ['foo'],
                ],
            ],
        ];

        $routeProvider = $this->createRouteProvider([
            DummyChildEntity::class.'::foo' => [
                $subscription,
                [
                    'routeName' => 'child_route',
                    'routeParams' => [],
                ],
            ],
            DummyParentEntity::class.'::foo' => [$subscription],
        ], false);

        $entity = new DummyChildEntity();
        $entity->foo = 1;

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: $entity,
            entityChangeSet: [
                'foo' => [null, 1],
            ],
        )];

        self::assertCount(2, $routes);
        self::assertSame(['name' => 'foo_route', 'params' => ['param' => 1], 'context' => [], 'properties' => ['foo']], self::toArray($routes[0]));
        self::assertSame(['name' => 'child_route', 'params' => [], 'context' => [], 'properties' => ['foo']], self::toArray($routes[1]));
    }

    public function testSubscriptionAlsoRegisteredWithoutATargetGetsEveryChangedProperty(): void
    {
        $childRoute = ['routeName' => 'child_route'];
        $parentRoute = ['routeName' => 'parent_route'];

        // each subscription is found once without a target and once for a property, in opposite orders
        $routeProvider = $this->createRouteProvider([
            DummyChildEntity::class => [$childRoute],
            DummyChildEntity::class.'::foo' => [$parentRoute],
            DummyParentEntity::class => [$parentRoute],
            DummyParentEntity::class.'::foo' => [$childRoute],
        ], false);

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: new DummyChildEntity(),
            entityChangeSet: [
                'foo' => [null, 1],
                'bar' => [null, 2],
            ],
        )];

        self::assertSame([
            ['name' => 'child_route', 'params' => [], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'parent_route', 'params' => [], 'context' => [], 'properties' => ['foo', 'bar']],
        ], array_map(self::toArray(...), $routes));
    }

    public function testProvideRoutesToPurgeWithIf(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'if' => 'obj.test == true',
                ],
            ],
            'stdClass::foo' => [
                [
                    'routeName' => 'bar_route',
                    'if' => 'obj.test == true',
                ],
                [
                    'routeName' => 'baz_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['foo', 'bar'],
                        ],
                        'param2' => [
                            'type' => PropertyValues::type(),
                            'values' => ['baz'],
                        ],
                    ],
                    'if' => 'obj.test == true',
                ],
            ],
        ], true);

        $entity = new \stdClass();

        self::assertTrue($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: $entity,
            entityChangeSet: [
                'foo' => [null, null],
                'bar' => [null, null],
                'baz' => [null, null],
            ],
        )];

        self::assertCount(2, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRouteMatch::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo', 'bar', 'baz']], self::toArray($routes[0]));
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']], self::toArray($routes[1]));
    }

    public function testExceptionIsThrownWhenIfIsUsedWithoutExpressionLangInstalled(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'routeParams' => [],
                    'if' => 'obj.test == true',
                ],
            ],
        ], false);

        $entity = new \stdClass();

        $this->expectException(LogicException::class);

        [...$routeProvider->provideRoutesFor(Action::Create, $entity, [])];
    }

    public function testRouteParamsWithRawValuesAndEnumValues(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass::foo' => [
                [
                    'routeName' => 'foo_route',
                    'routeParams' => [
                        'foo' => [
                            'type' => CompoundValues::type(),
                            'values' => [
                                [
                                    'type' => RawValues::type(),
                                    'values' => ['foo', 1, null],
                                ],
                                [
                                    'type' => EnumValues::type(),
                                    'values' => [DummyStringEnum::class],
                                ],
                            ],
                            'optional' => true,
                        ],
                    ],
                ],
            ],
        ], false);

        $entity = new \stdClass();

        self::assertTrue($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Create,
            entity: $entity,
            entityChangeSet: [
                'foo' => [null, null],
                'bar' => [null, null],
                'baz' => [null, null],
            ],
        )];

        self::assertCount(6, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRouteMatch::class, $routes);

        // RawValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'foo'], 'context' => [], 'properties' => ['foo']], self::toArray($routes[0]));
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 1], 'context' => [], 'properties' => ['foo']], self::toArray($routes[1]));
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => null], 'context' => [], 'properties' => ['foo']], self::toArray($routes[2]));

        // EnumValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case1'], 'context' => [], 'properties' => ['foo']], self::toArray($routes[3]));
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case2'], 'context' => [], 'properties' => ['foo']], self::toArray($routes[4]));
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case3'], 'context' => [], 'properties' => ['foo']], self::toArray($routes[5]));
    }

    public function testRoutesCarryTheContextOfTheirSubscription(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'context' => ['throttle' => 8],
                ],
                [
                    'routeName' => 'bar_route',
                ],
            ],
        ], false);

        $routes = [...$routeProvider->provideRoutesFor(Action::Create, new \stdClass(), [])];

        self::assertCount(2, $routes);
        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => ['throttle' => 8], 'properties' => []], self::toArray($routes[0]));
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => []], self::toArray($routes[1]));
    }

    private function createRouteProvider(array $configuration, bool $withExpressionLang): CreatedEntityRouteProvider
    {
        $configurationLoader = self::createStub(ConfigurationLoaderInterface::class);
        $configurationLoader->method('load')
            ->willReturn(new Configuration($configuration));

        $expressionLanguage = null;
        if ($withExpressionLang) {
            $expressionLanguage = self::createStub(ExpressionLanguage::class);
            $expressionLanguage->method('evaluate')
                ->willReturnOnConsecutiveCalls(true, true, false);
        }

        $propertyAccessor = new PurgatoryPropertyAccessor(PropertyAccess::createPropertyAccessor());

        $routeParamValueResolvers = [
            PropertyValues::type() => static fn () => new PropertyValuesResolver($propertyAccessor),
            EnumValues::type() => static fn () => new EnumValuesResolver(),
            RawValues::type() => static fn () => new RawValuesResolver(),
        ];

        return new CreatedEntityRouteProvider(
            $configurationLoader,
            $expressionLanguage,
            new ServiceLocator($routeParamValueResolvers + [
                CompoundValues::type() => static fn () => new CompoundValuesResolver(new ServiceLocator($routeParamValueResolvers)),
            ]),
            $propertyAccessor,
        );
    }

    /**
     * @return array{name: string, params: array<string, ?scalar>, context: array<array-key, mixed>, properties: list<string>}
     */
    private static function toArray(PurgeRouteMatch $match): array
    {
        return [...(array) $match->route, 'properties' => $match->properties];
    }
}
