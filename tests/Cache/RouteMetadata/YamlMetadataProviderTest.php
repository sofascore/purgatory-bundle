<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\Cache\RouteMetadata;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\CompoundValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\DynamicValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\EnumValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\ExpressionValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\PropertyValues;
use Sofascore\PurgatoryBundle\Attribute\RouteParamValue\RawValues;
use Sofascore\PurgatoryBundle\Attribute\Target\ForGroups;
use Sofascore\PurgatoryBundle\Attribute\Target\ForProperties;
use Sofascore\PurgatoryBundle\Cache\RouteMetadata\RouteMetadata;
use Sofascore\PurgatoryBundle\Cache\RouteMetadata\YamlMetadataProvider;
use Sofascore\PurgatoryBundle\Exception\InvalidArgumentException;
use Sofascore\PurgatoryBundle\Exception\RouteNotFoundException;
use Sofascore\PurgatoryBundle\Exception\RuntimeException;
use Sofascore\PurgatoryBundle\Exception\UnknownYamlTagException;
use Sofascore\PurgatoryBundle\Listener\Enum\Action;
use Sofascore\PurgatoryBundle\Tests\Cache\RouteMetadata\Fixtures\DummyClass;
use Sofascore\PurgatoryBundle\Tests\Cache\RouteMetadata\Fixtures\DummyEnum;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

#[CoversClass(YamlMetadataProvider::class)]
final class YamlMetadataProviderTest extends TestCase
{
    private const SCHEMA = __DIR__.'/../../../config/schema/purge-subscriptions.schema.json';

    public function testRouteMetadata(): void
    {
        $collection = new RouteCollection();

        $fooBarRoute = new Route(path: '/foo/bar');
        $fooBazRoute = new Route(path: '/foo/baz');

        $collection->add(name: 'foo_bar', route: $fooBarRoute);
        $collection->add(name: 'foo_baz', route: $fooBazRoute);

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_simple.yaml',
            ],
        );

        /** @var RouteMetadata[] $metadata */
        $metadata = [...$provider->provide()];

        self::assertContainsOnlyInstancesOf(RouteMetadata::class, $metadata);
        self::assertCount(2, $metadata);

        self::assertSame('foo_bar', $metadata[0]->routeName);
        self::assertSame('foo_baz', $metadata[1]->routeName);

        self::assertSame($fooBarRoute, $metadata[0]->route);
        self::assertSame($fooBazRoute, $metadata[1]->route);

        self::assertSame('Foo', $metadata[0]->purgeOn->class);
        self::assertSame('Bar', $metadata[1]->purgeOn->class);

        self::assertNull($metadata[0]->purgeOn->target);
        self::assertEquals(new ForProperties('bar'), $metadata[1]->purgeOn->target);

        self::assertNull($metadata[0]->purgeOn->routeParams);
        self::assertEquals([
            'param1' => new PropertyValues('bar'),
            'param2' => new PropertyValues('bar', 'baz'),
        ], $metadata[1]->purgeOn->routeParams);

        self::assertNull($metadata[0]->purgeOn->if);
        self::assertEquals(new Expression('obj.isActive() === true'), $metadata[1]->purgeOn->if);

        self::assertNull($metadata[0]->purgeOn->actions);
        self::assertSame([Action::Create], $metadata[1]->purgeOn->actions);
    }

    public function testRouteMetadataWithTags(): void
    {
        $collection = new RouteCollection();

        $fooBarRoute = new Route(path: '/foo/bar');

        $collection->add(name: 'foo_bar', route: $fooBarRoute);

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_tags.yaml',
            ],
        );

        /** @var RouteMetadata[] $metadata */
        $metadata = [...$provider->provide()];

        self::assertContainsOnlyInstancesOf(RouteMetadata::class, $metadata);
        self::assertCount(1, $metadata);
        self::assertSame('foo_bar', $metadata[0]->routeName);
        self::assertSame($fooBarRoute, $metadata[0]->route);
        self::assertSame('Foo', $metadata[0]->purgeOn->class);
        self::assertEquals(new ForGroups(['group1', 'group2']), $metadata[0]->purgeOn->target);
        self::assertEquals([
            'param1' => new PropertyValues('bar', 'baz'),
            'param2' => new RawValues(1, 2),
            'param3' => new EnumValues(DummyEnum::class),
            'param4' => new CompoundValues(
                new RawValues(0),
                new EnumValues(DummyEnum::class),
            ),
            'param5' => new DynamicValues('foo'),
            'param6' => new DynamicValues('foo', 'bar'),
            'param7' => new DynamicValues([DummyClass::class, 'getValues']),
            'param8' => new DynamicValues([DummyClass::class, 'getValues'], 'bar'),
            'param9' => new DynamicValues([DummyClass::class, 'getValues']),
            'param10' => new DynamicValues([DummyClass::class, 'getValues'], 'bar'),
            'param11' => new ExpressionValues('constant("App\\\\Foo::MAP")[obj.geValue()]'),
            'param12' => new CompoundValues(
                new DynamicValues([DummyClass::class, 'getValues'], 'bar'),
            ),
        ], $metadata[0]->purgeOn->routeParams);
        self::assertNull($metadata[0]->purgeOn->if);
        self::assertNull($metadata[0]->purgeOn->actions);
    }

    public function testRouteMetadataWithCallableIf(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_callable_if.yaml',
            ],
        );

        /** @var RouteMetadata[] $metadata */
        $metadata = [...$provider->provide()];

        self::assertCount(2, $metadata);
        self::assertSame([DummyClass::class, 'isValid'], $metadata[0]->purgeOn->if);
        self::assertSame([DummyClass::class, 'isValid'], $metadata[1]->purgeOn->if);
    }

    public function testRouteMetadataWithContext(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_context.yaml',
            ],
        );

        /** @var RouteMetadata[] $metadata */
        $metadata = [...$provider->provide()];

        self::assertCount(2, $metadata);
        self::assertSame(['throttle' => 8, 'reasons' => ['comment', 'rating'], 'action' => Action::Delete], $metadata[0]->purgeOn->context);
        self::assertSame(['throttle' => 8, 'reasons' => ['comment', 'rating'], 'action' => Action::Delete], $metadata[0]->context);
        self::assertSame([], $metadata[1]->purgeOn->context);
    }

    public function testMultipleRouteMetadata(): void
    {
        $collection = new RouteCollection();

        $fooBarRoute = new Route(path: '/foo/bar');

        $collection->add(name: 'foo_bar', route: $fooBarRoute);

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_multiple.yaml',
            ],
        );

        /** @var RouteMetadata[] $metadata */
        $metadata = [...$provider->provide()];

        self::assertContainsOnlyInstancesOf(RouteMetadata::class, $metadata);
        self::assertCount(2, $metadata);

        self::assertSame('foo_bar', $metadata[0]->routeName);
        self::assertSame('foo_bar', $metadata[1]->routeName);

        self::assertSame($fooBarRoute, $metadata[0]->route);
        self::assertSame($fooBarRoute, $metadata[1]->route);

        self::assertSame('Foo', $metadata[0]->purgeOn->class);
        self::assertSame('Qux', $metadata[1]->purgeOn->class);

        self::assertEquals(new ForProperties(['bar', 'baz']), $metadata[0]->purgeOn->target);
        self::assertEquals(new ForProperties('corge'), $metadata[1]->purgeOn->target);

        self::assertEquals([
            'param1' => new RawValues(1, 2),
            'param2' => new EnumValues(DummyEnum::class),
        ], $metadata[0]->purgeOn->routeParams);
        self::assertNull($metadata[1]->purgeOn->routeParams);

        self::assertNull($metadata[0]->purgeOn->if);
        self::assertEquals(new Expression('obj.isActive() === true'), $metadata[1]->purgeOn->if);

        self::assertSame([Action::Create, Action::Update], $metadata[0]->purgeOn->actions);
        self::assertSame([Action::Delete], $metadata[1]->purgeOn->actions);
    }

    public function testExceptionIsThrownForInvalidYaml(): void
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn(new RouteCollection());

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                $file = __DIR__.'/Fixtures/config/purge_on_invalid.yaml',
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The file "%s" does not contain valid YAML: ', $file));

        [...$provider->provide()];
    }

    public function testExceptionIsThrownIfParsedYamlIsNotAnArray(): void
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn(new RouteCollection());

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                $file = __DIR__.'/Fixtures/config/purge_on_not_array.yaml',
            ],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Expected the parsed YAML of file "%s" to be an array, got "string".', $file));

        [...$provider->provide()];
    }

    public function testExceptionIsThrownForUnsupportedKeys(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_unsupported_keys.yaml',
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "foo_bar" contains unsupported keys "one", "two", supported ones are');

        [...$provider->provide()];
    }

    public function testExceptionIsThrownForNonArrayContext(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_invalid_context.yaml',
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "foo_bar" has a "context" of type "int", expected an array.');

        [...$provider->provide()];
    }

    public function testInvalidPurgeSubscriptionNamesTheRoute(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_invalid_actions.yaml',
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        // The rest of the message, the enum name, is quoted on PHP 8.1 only
        $this->expectExceptionMessage('Route "foo_bar" has an invalid purge subscription: "nope" is not a valid backing value for enum');

        [...$provider->provide()];
    }

    public function testExceptionIsThrownForTagInContext(): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_with_tag_in_context.yaml',
            ],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Route "foo_bar" has an invalid purge subscription: The context may only contain scalars, enums, nulls and arrays, got "Symfony\Component\Yaml\Tag\TaggedValue".');

        [...$provider->provide()];
    }

    public function testExceptionIsThrownForInvalidRoute(): void
    {
        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn(new RouteCollection());

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/purge_on_simple.yaml',
            ],
        );

        $this->expectException(RouteNotFoundException::class);
        $this->expectExceptionMessage('The route "foo_bar" does not exist.');

        [...$provider->provide()];
    }

    #[TestWith(['purge_on_with_unknown_target_tag.yaml', 'Unknown YAML tag "for_unknown" provided, known tags are "for_groups", "for_properties".'])]
    #[TestWith(['purge_on_with_unknown_route_param_tag.yaml', 'Unknown YAML tag "unknown" provided, known tags are "compound", "dynamic", "enum", "expression", "property", "raw".'])]
    public function testExceptionIsThrownForUnknownTags(string $file, string $message): void
    {
        $collection = new RouteCollection();
        $collection->add(name: 'foo_bar', route: new Route(path: '/foo/bar'));

        $router = self::createStub(RouterInterface::class);
        $router->method('getRouteCollection')
            ->willReturn($collection);

        $provider = new YamlMetadataProvider(
            router: $router,
            files: [
                __DIR__.'/Fixtures/config/'.$file,
            ],
        );

        $this->expectException(UnknownYamlTagException::class);
        $this->expectExceptionMessage($message);

        [...$provider->provide()];
    }

    #[TestWith(['purge_on_simple.yaml'])]
    #[TestWith(['purge_on_with_tags.yaml'])]
    #[TestWith(['purge_on_with_callable_if.yaml'])]
    #[TestWith(['purge_on_with_context.yaml'])]
    #[TestWith(['purge_on_multiple.yaml'])]
    public function testSchemaAcceptsValidFile(string $file): void
    {
        self::assertSame([], self::validateAgainstSchema(__DIR__.'/Fixtures/config/'.$file));
    }

    #[TestWith(['purge_on_not_array.yaml'])]
    #[TestWith(['purge_on_unsupported_keys.yaml'])]
    #[TestWith(['purge_on_with_unsupported_key.yaml'])]
    #[TestWith(['purge_on_with_invalid_context.yaml'])]
    #[TestWith(['purge_on_with_invalid_actions.yaml'])]
    public function testSchemaRejectsInvalidFile(string $file): void
    {
        self::assertNotSame([], self::validateAgainstSchema(__DIR__.'/Fixtures/config/'.$file));
    }

    public function testSchemaAllowsTheSupportedKeys(): void
    {
        /** @var array{definitions: array{purgeSubscription: array{properties: array<string, mixed>}}} $schema */
        $schema = json_decode((string) file_get_contents(self::SCHEMA), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEqualsCanonicalizing(
            (new \ReflectionClassConstant(YamlMetadataProvider::class, 'ALLOWED_KEYS'))->getValue(),
            array_keys($schema['definitions']['purgeSubscription']['properties']),
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private static function validateAgainstSchema(string $file): array
    {
        $data = Yaml::parseFile($file, Yaml::PARSE_CONSTANT | Yaml::PARSE_CUSTOM_TAGS | Yaml::PARSE_OBJECT_FOR_MAP);

        $error = (new Validator())->validate(
            json_decode(json_encode(self::replaceTagsWithValues($data), \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR),
            json_decode((string) file_get_contents(self::SCHEMA), flags: \JSON_THROW_ON_ERROR),
        )->error();

        return null !== $error ? (new ErrorFormatter())->format($error) : [];
    }

    private static function replaceTagsWithValues(mixed $data): mixed
    {
        if ($data instanceof TaggedValue) {
            return self::replaceTagsWithValues($data->getValue());
        }

        if ($data instanceof \stdClass) {
            return (object) array_map(self::replaceTagsWithValues(...), (array) $data);
        }

        return \is_array($data) ? array_map(self::replaceTagsWithValues(...), $data) : $data;
    }
}
