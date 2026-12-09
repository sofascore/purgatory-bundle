<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess;

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Sofascore\PurgatoryBundle\Exception\PropertyNotAccessibleException;
use Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess\PurgatoryPropertyAccessor;
use Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Bar;
use Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Foo;
use Symfony\Component\PropertyAccess\Exception\InvalidPropertyPathException;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\NoSuchPropertyException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessorBuilder;

#[CoversClass(PurgatoryPropertyAccessor::class)]
final class PurgatoryPropertyAccessorTest extends TestCase
{
    private PurgatoryPropertyAccessor $purgatoryPropertyAccessor;

    protected function setUp(): void
    {
        $propertyAccessorBuilder = PropertyAccess::createPropertyAccessorBuilder();

        if (self::hasNativeWildcardReads()) {
            $propertyAccessorBuilder->enableWildcardReads();
        }

        $this->purgatoryPropertyAccessor = new PurgatoryPropertyAccessor(
            propertyAccessor: $propertyAccessorBuilder->getPropertyAccessor(),
        );
    }

    protected function tearDown(): void
    {
        unset($this->purgatoryPropertyAccessor);
        parent::tearDown();
    }

    #[DataProvider('traversableProvider')]
    public function testReadPath(object $object, string $propertyPath, array $expectedResult): void
    {
        self::assertTrue($this->purgatoryPropertyAccessor->isReadable($object, $propertyPath));
        self::assertSame(
            expected: $expectedResult,
            actual: $this->purgatoryPropertyAccessor->getValue($object, $propertyPath),
        );
    }

    public static function traversableProvider(): iterable
    {
        yield 'collection of nested entities from depth 1' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(id: 1, children: new ArrayCollection([])),
                    new Foo(id: 2, children: new ArrayCollection([])),
                    new Foo(id: 3, children: new ArrayCollection([])),
                ]),
            ),
            'propertyPath' => 'children[*].id',
            'expectedResult' => [1, 2, 3],
        ];

        yield 'array of nested entities from depth 1' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(id: 1, children: new ArrayCollection([])),
                    new Foo(id: 2, children: new ArrayCollection([])),
                    new Foo(id: 3, children: new ArrayCollection([])),
                ]),
            ),
            'propertyPath' => 'childrenArray[*].id',
            'expectedResult' => [1, 2, 3],
        ];

        yield 'collection of nested entities from depth 2' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(
                        id: 1,
                        children: new ArrayCollection([
                            new Foo(id: 1000, children: new ArrayCollection([])),
                            new Foo(id: 1001, children: new ArrayCollection([])),
                            new Foo(id: 1002, children: new ArrayCollection([])),
                        ]),
                    ),
                    new Foo(
                        id: 2,
                        children: new ArrayCollection([]),
                    ),
                    new Foo(
                        id: 1,
                        children: new ArrayCollection([
                            new Foo(id: 1003, children: new ArrayCollection([])),
                            new Foo(id: 1004, children: new ArrayCollection([])),
                            new Foo(id: 1005, children: new ArrayCollection([])),
                        ]),
                    ),
                ]),
            ),
            'propertyPath' => 'children[*].children[*].id',
            'expectedResult' => [1000, 1001, 1002, 1003, 1004, 1005],
        ];

        yield 'array of nested entities from depth 2' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(
                        id: 1,
                        children: new ArrayCollection([
                            new Foo(id: 1000, children: new ArrayCollection([])),
                            new Foo(id: 1001, children: new ArrayCollection([])),
                            new Foo(id: 1002, children: new ArrayCollection([])),
                        ]),
                    ),
                    new Foo(
                        id: 2,
                        children: new ArrayCollection([]),
                    ),
                    new Foo(
                        id: 1,
                        children: new ArrayCollection([
                            new Foo(id: 1003, children: new ArrayCollection([])),
                            new Foo(id: 1004, children: new ArrayCollection([])),
                            new Foo(id: 1005, children: new ArrayCollection([])),
                        ]),
                    ),
                ]),
            ),
            'propertyPath' => 'children[*].childrenArray[*].id',
            'expectedResult' => [1000, 1001, 1002, 1003, 1004, 1005],
        ];

        $grandchildren = [
            new Foo(id: 1000, children: new ArrayCollection([])),
            new Foo(id: 1001, children: new ArrayCollection([])),
            new Foo(id: 1002, children: new ArrayCollection([])),
        ];

        yield 'arrays read from every element are merged' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(id: 1, children: new ArrayCollection([$grandchildren[0], $grandchildren[1]])),
                    new Foo(id: 2, children: new ArrayCollection([])),
                    new Foo(id: 3, children: new ArrayCollection([$grandchildren[2]])),
                ]),
            ),
            'propertyPath' => 'children[*].childrenArray',
            'expectedResult' => $grandchildren,
        ];

        yield 'arrays read from every element of nested collections are merged' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([
                    new Foo(
                        id: 1,
                        children: new ArrayCollection([
                            new Foo(id: 10, children: new ArrayCollection([$grandchildren[0]])),
                            new Foo(id: 11, children: new ArrayCollection([$grandchildren[1]])),
                        ]),
                    ),
                    new Foo(
                        id: 2,
                        children: new ArrayCollection([
                            new Foo(id: 20, children: new ArrayCollection([$grandchildren[2]])),
                        ]),
                    ),
                ]),
            ),
            'propertyPath' => 'children[*].children[*].childrenArray',
            'expectedResult' => $grandchildren,
        ];
    }

    #[DataProvider('nativeWildcardReadsProvider')]
    #[RequiresMethod(PropertyAccessorBuilder::class, 'enableWildcardReads')]
    public function testReadPathWithNativeWildcardReads(array $array, string $propertyPath, mixed $expectedResult): void
    {
        self::assertTrue($this->purgatoryPropertyAccessor->isReadable($array, $propertyPath));
        self::assertSame(
            expected: $expectedResult,
            actual: $this->purgatoryPropertyAccessor->getValue($array, $propertyPath),
        );
    }

    public static function nativeWildcardReadsProvider(): iterable
    {
        yield 'trailing wildcard' => [
            'array' => ['tags' => ['a', 'b']],
            'propertyPath' => '[tags][*]',
            'expectedResult' => ['a', 'b'],
        ];

        yield 'wildcard followed by an index' => [
            'array' => [['id' => 1], ['id' => 2]],
            'propertyPath' => '[*][id]',
            'expectedResult' => [1, 2],
        ];

        yield 'nested trailing wildcards' => [
            'array' => ['posts' => [['tags' => ['a', 'b']], ['tags' => []], ['tags' => ['c']]]],
            'propertyPath' => '[posts][*][tags][*]',
            'expectedResult' => ['a', 'b', 'c'],
        ];

        yield 'nested null-safe wildcards' => [
            'array' => ['posts' => [['tags' => ['a', 'b']], ['tags' => []], ['tags' => ['c']]]],
            'propertyPath' => '[posts][*?][tags][*?]',
            'expectedResult' => ['a', 'b', 'c'],
        ];

        yield 'nested arrays read from every element are merged one level' => [
            'array' => ['posts' => [['tags' => [['a', 'b'], ['c']]], ['tags' => [['d']]]]],
            'propertyPath' => '[posts][*][tags]',
            'expectedResult' => [['a', 'b'], ['c'], ['d']],
        ];

        yield 'escaped wildcard reads the "*" index' => [
            'array' => ['*' => ['id' => 1]],
            'propertyPath' => '[\*][id]',
            'expectedResult' => 1,
        ];
    }

    #[DataProvider('nullSafeProvider')]
    public function testNullSafeCollectionPath(object $object, string $propertyPath, mixed $expectedResult): void
    {
        self::assertTrue($this->purgatoryPropertyAccessor->isReadable($object, $propertyPath));
        self::assertSame(
            expected: $expectedResult,
            actual: $this->purgatoryPropertyAccessor->getValue($object, $propertyPath),
        );
    }

    public static function nullSafeProvider(): iterable
    {
        yield 'null-safe parent short-circuits to null' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                linked: null,
            ),
            'propertyPath' => 'linked?.children[*].id',
            'expectedResult' => null,
        ];

        yield 'null-safe parent present with populated collection yields values' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                linked: new Foo(
                    id: 1,
                    children: new ArrayCollection([
                        new Foo(id: 10, children: new ArrayCollection([])),
                        new Foo(id: 11, children: new ArrayCollection([])),
                    ]),
                ),
            ),
            'propertyPath' => 'linked?.children[*].id',
            'expectedResult' => [10, 11],
        ];

        yield 'null-safe collection element resolving to null short-circuits to null' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                nullableChildren: null,
            ),
            'propertyPath' => 'nullableChildren?[*].id',
            'expectedResult' => null,
        ];

        yield 'nested null-safe short-circuit contributes a null entry, consistent with a scalar leaf' => [
            'object' => new Foo(
                id: 0,
                children: new ArrayCollection([
                    new Foo(id: 1, children: new ArrayCollection([]), linked: null),
                    new Foo(
                        id: 2,
                        children: new ArrayCollection([]),
                        linked: new Foo(
                            id: 20,
                            children: new ArrayCollection([
                                new Foo(id: 100, children: new ArrayCollection([])),
                                new Foo(id: 101, children: new ArrayCollection([])),
                            ]),
                        ),
                    ),
                ]),
            ),
            'propertyPath' => 'children[*].linked?.children[*].id',
            'expectedResult' => [null, 100, 101],
        ];
    }

    #[DataProvider('notTraversableProvider')]
    public function testNotTraversableThrows(object $object, string $propertyPath, string $expectedPreviousClass, string $expectedPreviousMessage): void
    {
        self::assertFalse($this->purgatoryPropertyAccessor->isReadable($object, $propertyPath));

        try {
            $this->purgatoryPropertyAccessor->getValue($object, $propertyPath);
            self::fail('Expected a PropertyNotAccessibleException to be thrown.');
        } catch (PropertyNotAccessibleException $exception) {
            self::assertSame($object::class, $exception->class);
            self::assertSame($propertyPath, $exception->property);
            self::assertSame(
                \sprintf('Unable to access property path "%s" on "%s".', $propertyPath, $object::class),
                $exception->getMessage(),
            );
            self::assertInstanceOf($expectedPreviousClass, $exception->getPrevious());
            self::assertSame($expectedPreviousMessage, $exception->getPrevious()->getMessage());
        }
    }

    public static function notTraversableProvider(): iterable
    {
        yield 'scalar value is not iterable' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([]),
            ),
            'propertyPath' => 'id[*].id',
            ...self::hasNativeWildcardReads() ? [
                'expectedPreviousClass' => UnexpectedTypeException::class,
                'expectedPreviousMessage' => 'PropertyAccessor requires a graph of objects or arrays to operate on, but it found type "integer" while trying to traverse path "id[*].id" at property "*".',
            ] : [
                'expectedPreviousClass' => NoSuchIndexException::class,
                'expectedPreviousMessage' => 'Cannot expand the wildcard in path "id[*].id" because the value of type "int" is not iterable.',
            ],
        ];

        yield 'non-iterable object' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                linked: new Foo(id: 1, children: new ArrayCollection([])),
            ),
            'propertyPath' => 'linked[*].id',
            'expectedPreviousClass' => NoSuchIndexException::class,
            'expectedPreviousMessage' => \sprintf('Cannot expand the wildcard in path "linked[*].id" because the value of type "%s" is not iterable.', Foo::class),
        ];

        // @TODO Remove the check when Symfony <8.2 support is dropped
        if (self::hasNativeWildcardReads()) {
            yield 'wildcard without a base path on a non-iterable object' => [
                'object' => new Foo(
                    id: 1,
                    children: new ArrayCollection([]),
                ),
                'propertyPath' => '[*].id',
                'expectedPreviousClass' => NoSuchIndexException::class,
                'expectedPreviousMessage' => \sprintf('Cannot expand the wildcard in path "[*].id" because the value of type "%s" is not iterable.', Foo::class),
            ];
        }

        yield 'non-null-safe collection resolving to null' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                nullableChildren: null,
            ),
            'propertyPath' => 'nullableChildren[*].id',
            ...self::hasNativeWildcardReads() ? [
                'expectedPreviousClass' => UnexpectedTypeException::class,
                'expectedPreviousMessage' => 'PropertyAccessor requires a graph of objects or arrays to operate on, but it found type "NULL" while trying to traverse path "nullableChildren[*].id" at property "*".',
            ] : [
                'expectedPreviousClass' => NoSuchIndexException::class,
                'expectedPreviousMessage' => 'Cannot expand the wildcard in path "nullableChildren[*].id" because the value of type "null" is not iterable.',
            ],
        ];

        yield 'null-safe parent present but non-null-safe collection resolving to null' => [
            'object' => new Foo(
                id: 100,
                children: new ArrayCollection([]),
                linked: new Foo(
                    id: 1,
                    children: new ArrayCollection([]),
                    nullableChildren: null,
                ),
            ),
            'propertyPath' => 'linked?.nullableChildren[*].id',
            ...self::hasNativeWildcardReads() ? [
                'expectedPreviousClass' => UnexpectedTypeException::class,
                'expectedPreviousMessage' => 'PropertyAccessor requires a graph of objects or arrays to operate on, but it found type "NULL" while trying to traverse path "linked?.nullableChildren[*].id" at property "*".',
            ] : [
                'expectedPreviousClass' => NoSuchIndexException::class,
                'expectedPreviousMessage' => 'Cannot expand the wildcard in path "linked?.nullableChildren[*].id" because the value of type "null" is not iterable.',
            ],
        ];
    }

    #[DataProvider('notAccessibleProvider')]
    public function testNotAccessibleThrows(object $object, string $propertyPath, string $expectedPreviousMessage): void
    {
        self::assertFalse($this->purgatoryPropertyAccessor->isReadable($object, $propertyPath));

        try {
            $this->purgatoryPropertyAccessor->getValue($object, $propertyPath);
            self::fail('Expected a PropertyNotAccessibleException to be thrown.');
        } catch (PropertyNotAccessibleException $exception) {
            self::assertSame($object::class, $exception->class);
            self::assertSame($propertyPath, $exception->property);
            self::assertSame(
                \sprintf('Unable to access property path "%s" on "%s".', $propertyPath, $object::class),
                $exception->getMessage(),
            );
            self::assertInstanceOf(NoSuchPropertyException::class, $exception->getPrevious());
            self::assertSame($expectedPreviousMessage, $exception->getPrevious()->getMessage());
        }
    }

    public static function notAccessibleProvider(): iterable
    {
        yield 'non-existent property' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([]),
            ),
            'propertyPath' => 'nonExistentProperty',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "nonExistentProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Foo".',
        ];

        yield 'private property' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([]),
            ),
            'propertyPath' => 'privateProperty',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "privateProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Foo".',
        ];

        yield 'non-existent traversable property' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([]),
            ),
            'propertyPath' => 'nonExistentProperty[*].values',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "nonExistentProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Foo".',
        ];

        yield 'private traversable property' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([]),
            ),
            'propertyPath' => 'privateProperty[*].values',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "privateProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Foo".',
        ];

        yield 'non-existent property of a traversable child' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([
                    new Bar(id: 2),
                ]),
            ),
            'propertyPath' => 'children[*].nonExistentProperty',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "nonExistentProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Bar".',
        ];

        yield 'private property of a traversable child' => [
            'object' => new Foo(
                id: 1,
                children: new ArrayCollection([
                    new Bar(id: 2),
                ]),
            ),
            'propertyPath' => 'children[*].privateProperty',
            'expectedPreviousMessage' => 'Can\'t get a way to read the property "privateProperty" in class "Sofascore\PurgatoryBundle\Tests\RouteProvider\PropertyAccess\Fixtures\Bar".',
        ];
    }

    #[DataProvider('invalidPropertyPathProvider')]
    public function testInvalidPropertyPathThrows(string $propertyPath, string $expectedPreviousMessage): void
    {
        $object = new Foo(
            id: 1,
            children: new ArrayCollection([]),
        );

        foreach ([
            $this->purgatoryPropertyAccessor->isReadable(...),
            $this->purgatoryPropertyAccessor->getValue(...),
        ] as $method) {
            try {
                $method($object, $propertyPath);
                self::fail('Expected a PropertyNotAccessibleException to be thrown.');
            } catch (PropertyNotAccessibleException $exception) {
                self::assertSame(Foo::class, $exception->class);
                self::assertSame($propertyPath, $exception->property);
                self::assertInstanceOf(InvalidPropertyPathException::class, $exception->getPrevious());
                self::assertSame($expectedPreviousMessage, $exception->getPrevious()->getMessage());
            }
        }
    }

    public static function invalidPropertyPathProvider(): iterable
    {
        yield 'unclosed index' => [
            'propertyPath' => 'children[',
            'expectedPreviousMessage' => 'Could not parse property path "children[". Unexpected token "[" at position 8.',
        ];

        // @TODO Remove when Symfony <8.2 support is dropped
        if (!self::hasNativeWildcardReads()) {
            yield 'wildcard without a base path' => [
                'propertyPath' => '[*].id',
                'expectedPreviousMessage' => 'The property path should not be empty.',
            ];
        }
    }

    /**
     * @TODO Remove when Symfony <8.2 support is dropped
     */
    private static function hasNativeWildcardReads(): bool
    {
        return method_exists(PropertyAccessorBuilder::class, 'enableWildcardReads');
    }
}
