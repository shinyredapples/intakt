<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class TraitAliasReproductionTest extends TestCase
{
    private string $doubles;

    protected function setUp(): void
    {
        $this->doubles = new Filesystem()->tempnam(sys_get_temp_dir(), 'intakt-trait-alias-', '.php');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->doubles);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function wrongAnswers(): iterable
    {
        yield 'the hidden method is missing' => [
            'public function testAgain(): void {}',
            'HidesTheOriginal::testRuns(): PHP says private, BetterReflection says missing',
        ];
        yield 'the hidden method is protected' => [
            'protected function testRuns(): void {} public function testAgain(): void {}',
            'HidesTheOriginal::testRuns(): PHP says private, BetterReflection says protected',
        ];
        yield 'the hidden method is public' => [
            'public function testRuns(): void {} public function testAgain(): void {}',
            'HidesTheOriginal::testRuns(): PHP says private, BetterReflection says public',
        ];
        yield 'the public alias is missing' => [
            'private function testRuns(): void {}',
            'KeepsTheAliasPublic::testAgain(): PHP says public, BetterReflection says missing',
        ];
        yield 'the public alias is private' => [
            'private function testRuns(): void {} private function testAgain(): void {}',
            'KeepsTheAliasPublic::testAgain(): PHP says public, BetterReflection says private',
        ];
    }

    #[DataProvider('wrongAnswers')]
    public function testAnyOtherVisibilityThanPhpGivesFailsTheReproduction(string $methods, string $line): void
    {
        $process = $this->reproduceWithReflectedMethods($methods);

        self::assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString($line, $process->getOutput());
        self::assertStringNotContainsString('REPRODUCTION PASSES', $process->getOutput());
    }

    public function testTheReproductionPassesWhenEveryVisibilityMatchesPhp(): void
    {
        $process = $this->reproduceWithReflectedMethods('private function testRuns(): void {} public function testAgain(): void {}');

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringEndsWith("\nREPRODUCTION PASSES\n", $process->getOutput());
    }

    private function reproduceWithReflectedMethods(string $methods): Process
    {
        new Filesystem()->dumpFile($this->doubles, <<<PHP
            <?php
            namespace PHPStan\\BetterReflection {
                final class BetterReflection { public function astLocator(): null { return null; } }
            }
            namespace PHPStan\\BetterReflection\\SourceLocator\\Type {
                final class StringSourceLocator {}
            }
            namespace PHPStan\\BetterReflection\\Reflector {
                final class ReflectedMethods { {$methods} }
                final class DefaultReflector
                {
                    public function reflectClass(string \$class): self { return \$this; }
                    public function getMethod(string \$name): ?\\ReflectionMethod
                    {
                        return method_exists(ReflectedMethods::class, \$name) ? new \\ReflectionMethod(ReflectedMethods::class, \$name) : null;
                    }
                }
            }
            PHP);

        $process = new Process([
            \PHP_BINARY,
            '-d',
            'auto_prepend_file='.$this->doubles,
            dirname(__DIR__, 2).'/upstream/phpstan-trait-alias-drops-visibility/reproduce.php',
        ]);
        $process->run();

        return $process;
    }
}
