<?php

declare(strict_types=1);

namespace Sofascore\PurgatoryBundle\Tests\RouteProvider\ExpressionLanguage;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Sofascore\PurgatoryBundle\RouteProvider\ExpressionLanguage\ExpressionLanguageProvider;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ExpressionLanguage\CompiledExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;

#[CoversClass(ExpressionLanguageProvider::class)]
final class ExpressionLanguageProviderTest extends TestCase
{
    public function testGetFunctions(): void
    {
        $functions = new class {
            public function __invoke(int $x, int $y): int
            {
                return $x + $y;
            }

            public function bar(int $x, int $y): int
            {
                return $x * $y;
            }
        };

        $functionsProvider = new ServiceLocator([
            'foo' => static fn () => $functions->__invoke(...),
            'bar' => static fn () => $functions->bar(...),
        ]);

        $expressionLanguage = new ExpressionLanguage(providers: [
            new ExpressionLanguageProvider($functionsProvider),
        ]);

        self::assertSame(13, $expressionLanguage->evaluate('foo(6, 7)'));
        self::assertSame(42, $expressionLanguage->evaluate('bar(6, 7)'));
    }

    #[RequiresMethod(CompiledExpressionLanguage::class, 'dumpCompiled')]
    public function testFunctionsInCompiledExpressions(): void
    {
        $functionsProvider = new ServiceLocator([
            'foo' => static fn () => static fn (int $x, int $y): int => $x + $y,
        ]);

        $expressionLanguage = new ExpressionLanguage(providers: [
            new ExpressionLanguageProvider($functionsProvider),
        ]);

        $file = tempnam(sys_get_temp_dir(), 'purgatory');

        try {
            file_put_contents($file, (new CompiledExpressionLanguage($expressionLanguage))->dumpCompiled(['foo(x, 7)']));

            self::assertArrayHasKey('foo(x, 7)', require $file);
            self::assertSame(13, (new CompiledExpressionLanguage($expressionLanguage, $file))->evaluate('foo(x, 7)', ['x' => 6]));
        } finally {
            unlink($file);
        }
    }
}
