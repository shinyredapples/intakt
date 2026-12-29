<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class TraitAliasQualifierCaseReproductionTest extends TestCase
{
    private string $doubles;

    #[TestWith(['ExactCase'])]
    #[TestWith(['OtherCaseQualifier'])]
    #[TestWith(['OtherCaseUse'])]
    public function testAnAliasMissingFromOneClassFailsTheReproduction(string $class): void
    {
        $process = $this->reproduceWithTheAliasMissingFrom($class);

        self::assertSame(1, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString($class.'::tryGo(): PHP says found, BetterReflection says missing', $process->getOutput());
        self::assertSame(1, substr_count($process->getOutput(), 'BetterReflection says missing'));
        self::assertStringNotContainsString('REPRODUCTION PASSES', $process->getOutput());
    }

    public function testTheReproductionPassesWhenEveryAliasIsFound(): void
    {
        $process = $this->reproduceWithTheAliasMissingFrom('');

        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
        self::assertStringEndsWith("\nREPRODUCTION PASSES\n", $process->getOutput());
    }

    protected function setUp(): void
    {
        $this->doubles = new Filesystem()->tempnam(sys_get_temp_dir(), 'intakt-trait-alias-case-', '.php');
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->doubles);
    }

    private function reproduceWithTheAliasMissingFrom(string $class): Process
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
                final class ReflectedClass
                {
                    public function __construct(private string \$name) {}
                    public function hasMethod(string \$method): bool { return '{$class}' !== \$this->name; }
                }
                final class DefaultReflector
                {
                    public function reflectClass(string \$class): ReflectedClass { return new ReflectedClass(\$class); }
                }
            }
            PHP);

        $process = new Process([
            PHP_BINARY,
            '-d',
            'auto_prepend_file='.$this->doubles,
            dirname(__DIR__, 2).'/upstream/phpstan-trait-alias-qualifier-case/reproduce.php',
        ]);
        $process->run();

        return $process;
    }
}
