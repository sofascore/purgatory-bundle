<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\RouteProvider\PropertyAccess;

use Sofascore\PurgatoryBundle\Exception\PropertyNotAccessibleException;
use Symfony\Component\PropertyAccess\Exception\AccessException;
use Symfony\Component\PropertyAccess\Exception\ExceptionInterface;
use Symfony\Component\PropertyAccess\Exception\NoSuchIndexException;
use Symfony\Component\PropertyAccess\Exception\UnexpectedTypeException;
use Symfony\Component\PropertyAccess\PropertyAccessorBuilder;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Component\PropertyAccess\PropertyPathInterface;

/**
 * @internal
 */
final class PurgatoryPropertyAccessor
{
    private const DELIMITER = '[*].';

    /**
     * @TODO Remove when Symfony <8.2 support is dropped
     */
    private readonly bool $nativeWildcardReads;

    /**
     * @param PropertyAccessorInterface $propertyAccessor on Symfony 8.2+ it must have wildcard reads enabled
     */
    public function __construct(
        private readonly PropertyAccessorInterface $propertyAccessor,
    ) {
        $this->nativeWildcardReads = method_exists(PropertyAccessorBuilder::class, 'enableWildcardReads');
    }

    /**
     * @param object|array<array-key, mixed> $objectOrArray
     *
     * @throws PropertyNotAccessibleException
     */
    public function getValue(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): mixed
    {
        try {
            if ($this->nativeWildcardReads) {
                return $this->doGetNativeValue($objectOrArray, $propertyPath);
            }

            return $this->doGetValue($objectOrArray, $propertyPath, (string) $propertyPath);
        } catch (ExceptionInterface $exception) {
            throw $this->createException($objectOrArray, $propertyPath, $exception);
        }
    }

    /**
     * Reads the path with the wildcard support of the property accessor, which returns a list
     * for every wildcard, and flattens those lists into one, just like {@see doGetValue()} does.
     *
     * @param object|array<array-key, mixed> $objectOrArray
     *
     * @throws ExceptionInterface
     */
    private function doGetNativeValue(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): mixed
    {
        $value = $this->propertyAccessor->getValue($objectOrArray, $propertyPath);

        if (!str_contains((string) $propertyPath, '[*]') && !str_contains((string) $propertyPath, '[*?]')) {
            return $value;
        }

        if (!$propertyPath instanceof PropertyPathInterface) {
            $propertyPath = new PropertyPath($propertyPath);
        }

        $wildcards = 0;

        for ($i = 0, $length = $propertyPath->getLength(); $i < $length; ++$i) {
            if ($propertyPath->isIndex($i) && '*' === $propertyPath->getElement($i)) {
                ++$wildcards;
            }
        }

        return self::flatten($value, $wildcards);
    }

    private static function flatten(mixed $value, int $depth): mixed
    {
        // A null-safe short-circuit before a wildcard yields null instead of a list
        if (0 === $depth || !\is_array($value)) {
            return $value;
        }

        $values = [];

        foreach ($value as $item) {
            $item = self::flatten($item, $depth - 1);
            $values[] = \is_array($item) ? $item : [$item];
        }

        return array_merge(...$values);
    }

    /**
     * Expands the wildcards itself, as the property accessor of Symfony <8.2 can't.
     *
     * @TODO Remove when Symfony <8.2 support is dropped
     *
     * @param object|array<array-key, mixed> $objectOrArray
     *
     * @throws ExceptionInterface
     */
    private function doGetValue(object|array $objectOrArray, string|PropertyPathInterface $propertyPath, string $fullPropertyPath): mixed
    {
        if (!str_contains((string) $propertyPath, self::DELIMITER)) {
            return $this->propertyAccessor->getValue($objectOrArray, $propertyPath);
        }

        /** @var array{0: string, 1: string} $propertyPathParts */
        $propertyPathParts = explode(separator: self::DELIMITER, string: (string) $propertyPath, limit: 2);

        $basePropertyPath = new PropertyPath($propertyPathParts[0]);
        $collection = $this->propertyAccessor->getValue($objectOrArray, $basePropertyPath);

        if (!is_iterable($collection)) {
            // Honor the null-safe operator: when the collection segment resolves to null because of
            // a null-safe short-circuit (e.g. "property?.collection[*].id" with a null "property"),
            // yield no values instead of throwing. A null collection not guarded by "?."
            // (e.g. "property.collection[*].id" where "collection" itself is null) is still an error.
            if (null === $collection && $this->isNullSafeCollection($objectOrArray, $basePropertyPath)) {
                return null;
            }

            // Mirrors the exception the native wildcard support added in Symfony 8.2 throws for a non-iterable object,
            // for a scalar or null it throws an UnexpectedTypeException instead
            throw new NoSuchIndexException(\sprintf('Cannot expand the wildcard in path "%s" because the value of type "%s" is not iterable.', $fullPropertyPath, get_debug_type($collection)));
        }

        $values = [];

        /** @var object|array<array-key, mixed> $item */
        foreach ($collection as $item) {
            /** @var scalar|list<?scalar>|null $value */
            $value = $this->doGetValue(
                objectOrArray: $item,
                propertyPath: $propertyPathParts[1],
                fullPropertyPath: $fullPropertyPath,
            );

            $values[] = \is_array($value) ? $value : [$value];
        }

        return array_merge(...$values);
    }

    /**
     * @param object|array<array-key, mixed> $objectOrArray
     *
     * @throws PropertyNotAccessibleException
     */
    public function isReadable(object|array $objectOrArray, string|PropertyPathInterface $propertyPath): bool
    {
        if ($this->nativeWildcardReads || !str_contains((string) $propertyPath, self::DELIMITER)) {
            try {
                return $this->propertyAccessor->isReadable($objectOrArray, $propertyPath);
            } catch (ExceptionInterface $exception) {
                throw $this->createException($objectOrArray, $propertyPath, $exception);
            }
        }

        try {
            $this->getValue($objectOrArray, $propertyPath);

            return true;
        } catch (PropertyNotAccessibleException $exception) {
            $previous = $exception->getPrevious();

            if ($previous instanceof AccessException || $previous instanceof UnexpectedTypeException) {
                return false;
            }

            throw $exception;
        }
    }

    /**
     * @param object|array<array-key, mixed> $objectOrArray
     */
    private function createException(object|array $objectOrArray, string|PropertyPathInterface $propertyPath, ExceptionInterface $previous): PropertyNotAccessibleException
    {
        return new PropertyNotAccessibleException(
            \is_array($objectOrArray) ? 'array' : $objectOrArray::class,
            (string) $propertyPath,
            $previous,
        );
    }

    /**
     * Determines whether a null collection segment is the legitimate result of a null-safe ("?.")
     * short-circuit, rather than the collection itself resolving to null.
     *
     * @param object|array<array-key, mixed> $objectOrArray
     */
    private function isNullSafeCollection(object|array $objectOrArray, PropertyPath $path): bool
    {
        if ($path->isNullSafe($path->getLength() - 1)) {
            return true;
        }

        $parent = $path->getParent();

        return null !== $parent && null === $this->propertyAccessor->getValue($objectOrArray, $parent);
    }
}
