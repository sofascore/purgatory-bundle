<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\RouteProvider;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\CompoundValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\EnumValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\PropertyValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\RawValues;
use Sofascore\PurgatoryBundle\Cache\Configuration\Configuration;
use Sofascore\PurgatoryBundle\Cache\Configuration\ConfigurationLoaderInterface;
use Sofascore\PurgatoryBundle\Exception\EntityMetadataNotFoundException;
use Sofascore\PurgatoryBundle\Exception\LogicException;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\CompoundValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\EnumValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\PropertyValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\RawValuesResolver;
use Sofascore\PurgatoryBundle\RouteProvider\AbstractEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Sofascore\PurgatoryBundle\RouteProvider\PurgeRoute;
use Sofascore\PurgatoryBundle\RouteProvider\RemovedEntityRouteProvider;
use Sofascore\PurgatoryBundle\Tests\Fixtures\DummyStringEnum;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\PropertyAccess\PropertyAccess;

#[CoversClass(AbstractEntityRouteProvider::class)]
#[CoversClass(RemovedEntityRouteProvider::class)]
final class RemovedEntityRouteProviderTest extends TestCase
{
    public function testProvideRoutesToPurgeWithoutIf(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                ],
            ],
            'stdClass::foo' => [
                [
                    'routeName' => 'bar_route',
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
                ],
                [
                    'routeName' => 'qux_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['foo', 'bar'],
                        ],
                        'param2' => [
                            'type' => PropertyValues::type(),
                            'values' => ['qux'],
                            'optional' => true,
                        ],
                    ],
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 1;
        $entity->bar = 2;
        $entity->baz = 3;
        $entity->qux = null;

        self::assertTrue($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(Action::Delete, $entity, [])];

        self::assertCount(6, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => []], (array) $routes[0]);
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => []], (array) $routes[1]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 1, 'param2' => 3], 'context' => [], 'properties' => []], (array) $routes[2]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 2, 'param2' => 3], 'context' => [], 'properties' => []], (array) $routes[3]);
        self::assertSame(['name' => 'qux_route', 'params' => ['param1' => 1, 'param2' => null], 'context' => [], 'properties' => []], (array) $routes[4]);
        self::assertSame(['name' => 'qux_route', 'params' => ['param1' => 2, 'param2' => null], 'context' => [], 'properties' => []], (array) $routes[5]);
    }

    public function testRoutesOfARemovedOrphanHaveThePropertiesItChanged(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [['routeName' => 'foo_route']],
            'stdClass::foo' => [['routeName' => 'bar_route']],
            'stdClass::bar' => [['routeName' => 'baz_route']],
        ], false);

        // Doctrine removes an orphan after it computes the change sets of the flush
        $routes = [...$routeProvider->provideRoutesFor(Action::Delete, new \stdClass(), ['foo' => [1, null]])];

        self::assertSame([
            ['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo']],
            ['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']],
            ['name' => 'baz_route', 'params' => [], 'context' => [], 'properties' => []],
        ], array_map(static fn (PurgeRoute $route): array => (array) $route, $routes));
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

        self::assertTrue($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(Action::Delete, $entity, [])];

        self::assertCount(2, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => []], (array) $routes[0]);
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => []], (array) $routes[1]);
    }

    public function testExceptionIsThrownWhenEntityMetadataIsNotFound(): void
    {
        $configurationLoader = self::createStub(ConfigurationLoaderInterface::class);
        $configurationLoader->method('load')
            ->willReturn(new Configuration([]));

        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::once())
            ->method('getManagerForClass')
            ->with(\stdClass::class)
            ->willReturn(null);

        $routeProvider = new RemovedEntityRouteProvider(
            $configurationLoader,
            null,
            new ServiceLocator([]),
            new PurgatoryPropertyAccessor(PropertyAccess::createPropertyAccessor()),
            $managerRegistry,
        );

        $this->expectException(EntityMetadataNotFoundException::class);

        [...$routeProvider->provideRoutesFor(Action::Delete, new \stdClass(), [])];
    }

    public function testExceptionIsThrownWhenIfIsUsedWithoutExpressionLangInstalled(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'if' => 'obj.test == true',
                ],
            ],
        ], false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('You cannot use expressions because the Symfony ExpressionLanguage component is not installed.');

        [...$routeProvider->provideRoutesFor(Action::Delete, new \stdClass(), [])];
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

        self::assertTrue($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));
        self::assertFalse($routeProvider->supports(Action::Update, $entity));

        $routes = [...$routeProvider->provideRoutesFor(Action::Delete, $entity, [])];

        self::assertCount(6, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        // RawValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'foo'], 'context' => [], 'properties' => []], (array) $routes[0]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 1], 'context' => [], 'properties' => []], (array) $routes[1]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => null], 'context' => [], 'properties' => []], (array) $routes[2]);

        // EnumValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case1'], 'context' => [], 'properties' => []], (array) $routes[3]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case2'], 'context' => [], 'properties' => []], (array) $routes[4]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case3'], 'context' => [], 'properties' => []], (array) $routes[5]);
    }

    private function createRouteProvider(array $configuration, bool $withExpressionLang): RemovedEntityRouteProvider
    {
        $configurationLoader = self::createStub(ConfigurationLoaderInterface::class);
        $configurationLoader->method('load')
            ->willReturn(new Configuration($configuration));

        $classMetadata = self::createStub(ClassMetadata::class);
        $classMetadata->method('getFieldNames')
            ->willReturn(['foo', 'bar', 'baz']);
        $classMetadata->method('getAssociationNames')
            ->willReturn([]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('getClassMetadata')
            ->with(\stdClass::class)
            ->willReturn($classMetadata);

        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->expects(self::once())
            ->method('getManagerForClass')
            ->with(\stdClass::class)
            ->willReturn($entityManager);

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

        return new RemovedEntityRouteProvider(
            $configurationLoader,
            $expressionLanguage,
            new ServiceLocator($routeParamValueResolvers + [
                CompoundValues::type() => static fn () => new CompoundValuesResolver(new ServiceLocator($routeParamValueResolvers)),
            ]),
            $propertyAccessor,
            $managerRegistry,
        );
    }
}
