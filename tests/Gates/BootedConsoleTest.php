<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\Mode;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(BootedConsole::class)]
final class BootedConsoleTest extends SandboxTestCase
{
    public function testTheParametersAreReadFromTheConsolesJsonListing(): void
    {
        $parameters = $this->parametersOf("<?php\necho in_array('--parameters', \$argv, true) ? '{\"kernel.environment\":\"prod\"}' : 'not json';\n");

        self::assertSame(['kernel.environment' => 'prod'], $parameters);
    }

    public function testAConsoleThatPrintsNoParameterListFailsWithItsErrorLine(): void
    {
        $parameters = $this->parametersOf("<?php\nfwrite(STDERR, \"boom: kernel broke\\n\");\necho 'not json';\n");

        self::assertSame('debug:container printed no parameter list in JSON, so the parameters cannot be read: boom: kernel broke', $parameters);
    }

    /**
     * @return array<mixed>|string
     */
    private function parametersOf(string $console): array|string
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/console', $console);
        $cache = ScratchDirectory::create('intakt-booted-console-test');
        self::assertInstanceOf(ScratchDirectory::class, $cache);

        try {
            return new BootedConsole(new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null), $cache)->parameters();
        } finally {
            $cache->discard();
        }
    }
}
