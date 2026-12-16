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

    public function testARunWhoseRouteLoadFailsInTheBootedConsoleLeavesNoScratchFolderBehind(): void
    {
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "if ('' !== (string) ini_get('auto_prepend_file')) {\n    exit(3);\n}\n\$input = new ArgvInput();");
        $before = self::scratchFolders();

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertFalse($result->isPassing(), $result->toJson());
        self::assertStringContainsString('debug:router exited with 3', $result->toJson());
        self::assertSame([], array_values(array_diff(self::scratchFolders(), $before)));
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
