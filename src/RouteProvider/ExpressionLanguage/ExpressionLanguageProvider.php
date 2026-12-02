<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\RouteProvider\ExpressionLanguage;

use Sofascore\PurgatoryBundle\Exception\LogicException;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * @internal
 */
final class ExpressionLanguageProvider implements ExpressionFunctionProviderInterface
{
    /**
     * @param ServiceProviderInterface<\Closure> $functionsProvider
     */
    public function __construct(
        private readonly ServiceProviderInterface $functionsProvider,
    ) {
    }

    public function getFunctions(): array
    {
        $functions = [];

        foreach ($this->functionsProvider->getProvidedServices() as $function => $_) {
            $functions[] = new ExpressionFunction(
                $function,
                // compiled code can't reach the functions provider, but compiled expressions
                // call a function through its evaluator when its compiler throws
                static fn () => throw new LogicException(\sprintf('The "%s" expression language function cannot be compiled.', $function)),
                fn (array $values, mixed ...$args): mixed => $this->functionsProvider->get($function)(...$args),
            );
        }

        return $functions;
    }
}
