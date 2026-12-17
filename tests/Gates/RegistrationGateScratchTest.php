<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\ConsoleErrors;
use Intakt\Gates\Registration\CommandDefinitions;
use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Registration\CommandsUseTheirAttribute;
use Intakt\Gates\RegistrationGate;
use Intakt\Gates\Routing\RouteLoads;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

// Because the test workers share nothing but the disk of the run, a gate run that left its kernel cache or a hook's scratch folder behind would fill the tests' temporary folder case by case.
#[CoversClass(RegistrationGate::class)]
#[CoversClass(BootedConsole::class)]
#[CoversClass(ScratchDirectory::class)]
#[UsesClass(RoutesUseTheirAttributes::class)]
#[UsesClass(RouteLoads::class)]
#[UsesClass(CommandsRegisteredByAttribute::class)]
#[UsesClass(CommandDefinitions::class)]
#[UsesClass(CommandsUseTheirAttribute::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateScratchTest extends RegistrationGateTestCase
{
    public function testAPassingRunOfTheRegistrationGateLeavesNoScratchFolderBehind(): void
    {
        $sandbox = $this->routeSandbox();
        $before = self::scratchFolders();

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertTrue($result->isPassing(), $result->toJson());
        self::assertSame([], array_values(array_diff(self::scratchFolders(), $before)));
    }

    // Because the hook loads the routes in a shutdown function the console runs after its command, a route file that throws only while the hook is prepended fails the hook's own load, in both runs or in the following one alone.
    #[DataProvider('routeFilesThatFailInTheHook')]
    public function testARunWhoseRouteLoadFailsInTheBootedConsoleLeavesNoScratchFolderBehind(string $routeFile): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/failing.php', $routeFile);
        $before = self::scratchFolders();

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertFalse($result->isPassing(), $result->toJson());
        self::assertStringContainsString('debug:router exited with 255', $result->toJson());
        self::assertSame([], array_values(array_diff(self::scratchFolders(), $before)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routeFilesThatFailInTheHook(): iterable
    {
        $import = "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n";

        yield 'in both runs' => [$import."if ('' !== (string) ini_get('auto_prepend_file')) {\n    throw new \\RuntimeException('route load');\n}\n\nreturn \$routes;\n"];
        yield 'in the following run alone' => [$import."if (\\Symfony\\Component\\Routing\\Route::class !== \$routes->get('probe_show_probe')::class) {\n    throw new \\RuntimeException('route load');\n}\n\nreturn \$routes;\n"];
    }

    public function testARunWhoseConsoleFailsAtOnceLeavesNoScratchFolderBehind(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('bin/console', "<?php\nexit(3);\n");
        $before = self::scratchFolders();

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertFalse($result->isPassing(), $result->toJson());
        self::assertSame([], array_values(array_diff(self::scratchFolders(), $before)));
    }

    /**
     * @return list<string>
     */
    private static function scratchFolders(): array
    {
        $folders = [];

        foreach (['intakt-registration', 'intakt-route-classes'] as $prefix) {
            $matched = glob(sys_get_temp_dir().'/'.$prefix.'-*');
            $folders = [...$folders, ...(false === $matched ? [] : $matched)];
        }

        return $folders;
    }
}
