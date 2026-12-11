<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\RouteProvider;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\PersistentCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhp;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\CompoundValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\EnumValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\PropertyValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\RawValues;
use Sofascore\PurgatoryBundle\Cache\Configuration\Configuration;
use Sofascore\PurgatoryBundle\Cache\Configuration\ConfigurationLoaderInterface;
use Sofascore\PurgatoryBundle\Exception\InvalidIfExpressionResultException;
use Sofascore\PurgatoryBundle\Exception\LogicException;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\CompoundValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\EnumValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\PropertyValuesResolver;
use Sofascore\PurgatoryBundle\RouteParamValueResolver\RawValuesResolver;
use Sofascore\PurgatoryBundle\RouteProvider\AbstractEntityRouteProvider;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Sofascore\PurgatoryBundle\RouteProvider\PurgeRoute;
use Sofascore\PurgatoryBundle\RouteProvider\UpdatedEntityRouteProvider;
use Sofascore\PurgatoryBundle\Tests\Fixtures\ClosureIfHolder;
use Sofascore\PurgatoryBundle\Tests\Fixtures\DummyStringEnum;
use Sofascore\PurgatoryBundle\Tests\Fixtures\IfCallables;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorBuilder;

#[CoversClass(AbstractEntityRouteProvider::class)]
#[CoversClass(UpdatedEntityRouteProvider::class)]
final class UpdatedEntityRouteProviderTest extends TestCase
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
            ],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 'new';
        $entity->bar = 2;
        $entity->baz = 3;

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['old', 'new'],
            ],
        )];

        self::assertCount(6, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[1]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 'new', 'param2' => 3], 'context' => [], 'properties' => ['foo']], (array) $routes[2]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 'old', 'param2' => 3], 'context' => [], 'properties' => ['foo']], (array) $routes[3]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 2, 'param2' => 3], 'context' => [], 'properties' => ['foo']], (array) $routes[4]);
        self::assertSame(['name' => 'baz_route', 'params' => ['param1' => 'old', 'param2' => 3], 'context' => [], 'properties' => ['foo']], (array) $routes[5]);
    }

    public function testSubscriptionTargetingSeveralChangedPropertiesIsProcessedOnceWithAllOldValues(): void
    {
        $subscription = [
            'routeName' => 'foo_route',
            'routeParams' => [
                'param' => [
                    'type' => PropertyValues::type(),
                    'values' => ['foo', 'bar'],
                ],
            ],
        ];

        $routeProvider = $this->createRouteProvider([
            'stdClass::foo' => [$subscription],
            'stdClass::bar' => [$subscription],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 'newFoo';
        $entity->bar = 'newBar';

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['oldFoo', 'newFoo'],
                'bar' => ['oldBar', 'newBar'],
            ],
        )];

        // old values come from the whole change set, so processing the subscription once,
        // under the first changed property, still purges the old value of the second one
        self::assertSame([
            ['name' => 'foo_route', 'params' => ['param' => 'newFoo'], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'foo_route', 'params' => ['param' => 'oldFoo'], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'foo_route', 'params' => ['param' => 'oldBar'], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'foo_route', 'params' => ['param' => 'newBar'], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'foo_route', 'params' => ['param' => 'oldFoo'], 'context' => [], 'properties' => ['foo', 'bar']],
            ['name' => 'foo_route', 'params' => ['param' => 'oldBar'], 'context' => [], 'properties' => ['foo', 'bar']],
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

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['old', 'new'],
            ],
        )];

        self::assertCount(2, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[1]);
    }

    public function testProvideRoutesToPurgeWithOldValues(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass::foo' => [
                [
                    'routeName' => 'foo_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['foo'],
                        ],
                    ],
                ],
                [
                    'routeName' => 'missing_route_param',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['foo'],
                        ],
                        'param2' => [
                            'type' => PropertyValues::type(),
                            'values' => ['bar'],
                        ],
                    ],
                ],
            ],
            'stdClass::embeddable.qux' => [
                [
                    'routeName' => 'embeddable_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['embeddable?.qux'],
                        ],
                    ],
                ],
            ],
            'stdClass::association' => [
                [
                    'routeName' => 'association_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['association.corge'],
                        ],
                    ],
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->foo = 'new';
        $entity->bar = null;
        $entity->baz = 3;
        $entity->embeddable = null;

        $association = new \stdClass();
        $association->corge = null;
        $entity->association = $association;

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $oldAssociation = new \stdClass();
        $oldAssociation->corge = 5;

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => [['one', 'two'], 'new'],
                'embeddable.qux' => [4, null],
                'association' => [$oldAssociation, null],
            ],
        )];

        self::assertCount(5, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => ['param1' => 'new'], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
        self::assertSame(['name' => 'foo_route', 'params' => ['param1' => 'one'], 'context' => [], 'properties' => ['foo']], (array) $routes[1]);
        self::assertSame(['name' => 'foo_route', 'params' => ['param1' => 'two'], 'context' => [], 'properties' => ['foo']], (array) $routes[2]);
        self::assertSame(['name' => 'embeddable_route', 'params' => ['param1' => 4], 'context' => [], 'properties' => ['embeddable.qux']], (array) $routes[3]);
        self::assertSame(['name' => 'association_route', 'params' => ['param1' => 5], 'context' => [], 'properties' => ['association']], (array) $routes[4]);
    }

    public function testOldValuesFromDereferencedCollectionAreSkipped(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass::pets' => [
                [
                    'routeName' => 'pets_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['pets[*].id'],
                        ],
                    ],
                ],
            ],
        ], false);

        $newPet = new \stdClass();
        $newPet->id = 3;

        $entity = new \stdClass();
        $entity->pets = new ArrayCollection([$newPet]);

        $oldPet1 = new \stdClass();
        $oldPet1->id = 1;
        $oldPet2 = new \stdClass();
        $oldPet2->id = 2;

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'pets' => new PersistentCollection(
                    self::createStub(EntityManagerInterface::class),
                    new ClassMetadata(\stdClass::class),
                    new ArrayCollection([$oldPet1, $oldPet2]),
                ),
            ],
        )];

        self::assertCount(1, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'pets_route', 'params' => ['param1' => 3], 'context' => [], 'properties' => ['pets']], (array) $routes[0]);
    }

    #[RequiresMethod(PropertyAccessorBuilder::class, 'enableWildcardReads')]
    public function testOldValuesOfArrayAreReadThroughWildcard(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass::translations' => [
                [
                    'routeName' => 'translations_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['translations[*][locale]'],
                        ],
                    ],
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->translations = [['locale' => 'en']];

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'translations' => [[['locale' => 'de'], ['locale' => 'fr']], $entity->translations],
            ],
        )];

        self::assertCount(3, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'translations_route', 'params' => ['param1' => 'en'], 'context' => [], 'properties' => ['translations']], (array) $routes[0]);
        self::assertSame(['name' => 'translations_route', 'params' => ['param1' => 'de'], 'context' => [], 'properties' => ['translations']], (array) $routes[1]);
        self::assertSame(['name' => 'translations_route', 'params' => ['param1' => 'fr'], 'context' => [], 'properties' => ['translations']], (array) $routes[2]);
    }

    public function testProvideRoutesToPurgeWithArrayAccess(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass::foo' => [
                [
                    'routeName' => 'foo_route',
                    'routeParams' => [
                        'param1' => [
                            'type' => PropertyValues::type(),
                            'values' => ['[foo]'],
                        ],
                    ],
                ],
            ],
        ], false);

        $entity = new class extends \stdClass implements \ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return property_exists($this, $offset);
            }

            public function offsetGet(mixed $offset): mixed
            {
                return $this->offsetExists($offset)
                    ? $this->{$offset}
                    : throw new \OutOfBoundsException(\sprintf('The property "%s" does not exist.', $offset));
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
                $this->{$offset} = $value;
            }

            public function offsetUnset(mixed $offset): void
            {
                unset($this->{$offset});
            }
        };
        $entity->foo = 'new';

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['old', 'new'],
            ],
        )];

        self::assertCount(1, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => ['param1' => 'new'], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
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

        $entity = new \stdClass();

        $this->expectException(LogicException::class);

        [...$routeProvider->provideRoutesFor(Action::Delete, $entity, [])];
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

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['old', 'new'],
            ],
        )];

        self::assertCount(6, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        // RawValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'foo'], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 1], 'context' => [], 'properties' => ['foo']], (array) $routes[1]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => null], 'context' => [], 'properties' => ['foo']], (array) $routes[2]);

        // EnumValueResolver
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case1'], 'context' => [], 'properties' => ['foo']], (array) $routes[3]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case2'], 'context' => [], 'properties' => ['foo']], (array) $routes[4]);
        self::assertSame(['name' => 'foo_route', 'params' => ['foo' => 'case3'], 'context' => [], 'properties' => ['foo']], (array) $routes[5]);
    }

    #[TestWith([null, 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got null.'])]
    #[TestWith([1, 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got int.'])]
    #[TestWith([0.0, 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got float.'])]
    #[TestWith(['false', 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got string.'])]
    #[TestWith([[true], 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got array.'])]
    #[TestWith([new \stdClass(), 'Expected the return value of "if" expression (obj.val) for route "foo_route" to be boolean, got stdClass.'])]
    public function testExceptionIsThrownOnInvalidIfReturnType(mixed $ifResult, string $expectedMessage): void
    {
        $configurationLoader = $this->createMock(ConfigurationLoaderInterface::class);
        $configurationLoader->expects(self::once())
            ->method('load')
            ->willReturn(new Configuration([
                'stdClass' => [
                    [
                        'routeName' => 'foo_route',
                        'if' => 'obj.val',
                    ],
                ],
            ]));

        $expressionLanguage = $this->createMock(ExpressionLanguage::class);
        $expressionLanguage->expects(self::once())
            ->method('evaluate')
            ->willReturn($ifResult);

        $routeProvider = new UpdatedEntityRouteProvider(
            configurationLoader: $configurationLoader,
            expressionLanguage: $expressionLanguage,
            routeParamValueResolverLocator: self::createStub(ContainerInterface::class),
            propertyAccessor: new PurgatoryPropertyAccessor(PropertyAccess::createPropertyAccessor()),
        );

        $this->expectException(InvalidIfExpressionResultException::class);
        $this->expectExceptionMessage($expectedMessage);
        [...$routeProvider->provideRoutesFor(Action::Update, new \stdClass(), [])];
    }

    #[RequiresPhp('>= 8.5.0')]
    public function testProvideRoutesToPurgeWithClosureIf(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'foo_route',
                    'if' => deepclone_to_array(ClosureIfHolder::RETURNS_TRUE),
                ],
            ],
            'stdClass::foo' => [
                [
                    'routeName' => 'bar_route',
                    'if' => deepclone_to_array(ClosureIfHolder::RETURNS_TRUE),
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
                    'if' => deepclone_to_array(ClosureIfHolder::RETURNS_FALSE),
                ],
            ],
        ], false);

        $entity = new \stdClass();

        self::assertTrue($routeProvider->supports(Action::Update, $entity));
        self::assertFalse($routeProvider->supports(Action::Delete, $entity));
        self::assertFalse($routeProvider->supports(Action::Create, $entity));

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [
                'foo' => ['old', 'new'],
            ],
        )];

        self::assertCount(2, $routes);
        self::assertContainsOnlyInstancesOf(PurgeRoute::class, $routes);

        self::assertSame(['name' => 'foo_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[0]);
        self::assertSame(['name' => 'bar_route', 'params' => [], 'context' => [], 'properties' => ['foo']], (array) $routes[1]);
    }

    public function testProvideRoutesToPurgeWithCallableIf(): void
    {
        $routeProvider = $this->createRouteProvider([
            'stdClass' => [
                [
                    'routeName' => 'true_route',
                    'if' => [IfCallables::class, 'isTrue'],
                ],
                [
                    'routeName' => 'false_route',
                    'if' => [IfCallables::class, 'isFalse'],
                ],
                [
                    'routeName' => 'inverse_route',
                    'if' => [IfCallables::class, 'isTrue'],
                    'inversePropertyPath' => 'related',
                ],
                [
                    'routeName' => 'inverse_null_route',
                    'if' => [IfCallables::class, 'isTrue'],
                    'inversePropertyPath' => 'missing',
                ],
            ],
        ], false);

        $entity = new \stdClass();
        $entity->related = new \stdClass();
        $entity->missing = null;

        $routes = [...$routeProvider->provideRoutesFor(
            action: Action::Update,
            entity: $entity,
            entityChangeSet: [],
        )];

        self::assertSame(
            [['name' => 'true_route', 'params' => [], 'context' => [], 'properties' => []], ['name' => 'inverse_route', 'params' => [], 'context' => [], 'properties' => []]],
            array_map(static fn (PurgeRoute $route): array => (array) $route, $routes),
        );
    }

    private function createRouteProvider(array $configuration, bool $withExpressionLang): UpdatedEntityRouteProvider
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

        $propertyAccessorBuilder = PropertyAccess::createPropertyAccessorBuilder();

        // @TODO Remove the check when Symfony <8.2 support is dropped
        if (method_exists($propertyAccessorBuilder, 'enableWildcardReads')) {
            $propertyAccessorBuilder->enableWildcardReads();
        }

        $propertyAccessor = new PurgatoryPropertyAccessor($propertyAccessorBuilder->getPropertyAccessor());

        $routeParamValueResolvers = [
            PropertyValues::type() => static fn () => new PropertyValuesResolver($propertyAccessor),
            EnumValues::type() => static fn () => new EnumValuesResolver(),
            RawValues::type() => static fn () => new RawValuesResolver(),
        ];

        return new UpdatedEntityRouteProvider(
            $configurationLoader,
            $expressionLanguage,
            new ServiceLocator($routeParamValueResolvers + [
                CompoundValues::type() => static fn () => new CompoundValuesResolver(new ServiceLocator($routeParamValueResolvers)),
            ]),
            $propertyAccessor,
        );
    }
}
