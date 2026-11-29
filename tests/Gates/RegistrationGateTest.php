<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\Registration\CommandsDeclaredByAttributes;
use Intakt\Gates\Registration\RoutesDeclaredByAttributes;
use Intakt\Gates\RegistrationGate;
use Intakt\Gates\RouteNamesGate;
use Intakt\Gates\Routing\OwnControllers;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(RegistrationGate::class)]
#[CoversClass(BootedConsole::class)]
#[CoversClass(OwnControllers::class)]
#[CoversClass(RoutesDeclaredByAttributes::class)]
#[CoversClass(CommandsDeclaredByAttributes::class)]
#[CoversClass(RouteNamesGate::class)]
#[CoversClass(RouteNamesFollowUseCases::class)]
final class RegistrationGateTest extends SandboxTestCase
{
    private const string PLAIN_COMMAND = "<?php\nnamespace Intakt\\Sandbox\\Config;\nfinal class PlainCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}\n";

    public function testARouteOfAnApplicationClassRegisteredInYamlFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('config/routes/board.yaml', "sandbox_yaml_board:\n    path: /yaml-board\n    controller: Intakt\\Sandbox\\Attributes\\ShowBoardController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "sandbox_yaml_board" (/yaml-board) of Intakt\Sandbox\Attributes\ShowBoardController is registered in config', $run->findingsOf('registration'));
    }

    public function testARouteOfAnApplicationClassRegisteredInPhpConfigFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('config/routes/board.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('sandbox_show_board', '/php-board')->controller('Intakt\\Sandbox\\Attributes\\ShowBoardController');\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "sandbox_show_board" (/php-board) of Intakt\Sandbox\Attributes\ShowBoardController is registered in config', $run->findingsOf('registration'));
    }

    public function testACommandOfAnApplicationClassTaggedInConfigFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Sandbox/Config/PlainCommand.php', self::PLAIN_COMMAND);
        $sandbox->write('config/services/commands.yaml', "services:\n    sandbox.plain:\n        class: Intakt\\Sandbox\\Config\\PlainCommand\n        tags: [{ name: console.command, command: 'sandbox:plain' }]\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Command "sandbox:plain" of service "sandbox.plain" (Intakt\Sandbox\Config\PlainCommand) is registered in config: its class carries no #[AsCommand]', $run->findingsOf('registration'));
    }

    public function testACommandTaggedUnderANameItsAttributeDoesNotDeclareFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('config/services/commands.yaml', "services:\n    Intakt\\Sandbox\\Attributes\\ProbeCommand:\n        tags: [{ name: console.command, command: 'sandbox:other' }]\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Command "sandbox:other" of service "Intakt\Sandbox\Attributes\ProbeCommand" (Intakt\Sandbox\Attributes\ProbeCommand) is registered in config: its #[AsCommand] declares only "sandbox:probe", "sandbox:try"', $run->findingsOf('registration'));
    }

    public function testARouteThatReusesAnAttributesNameAndPathForAnotherMethodFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Sandbox/Attributes/ShowBoardController.php', "<?php\nnamespace Intakt\\Sandbox\\Attributes;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\nfinal class ShowBoardController\n{\n    #[Route('/board', name: 'sandbox_show_board')]\n    public function show(): void {}\n    public function other(): void {}\n}\n");
        $sandbox->write('config/routes/board.yaml', "sandbox_show_board:\n    path: /board\n    controller: Intakt\\Sandbox\\Attributes\\ShowBoardController::other\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "sandbox_show_board" (/board) of Intakt\Sandbox\Attributes\ShowBoardController::other is registered in config', $run->findingsOf('registration'));
    }

    public function testAnAttributeRouteWithAContainerParameterInItsPathPassesTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Sandbox/Attributes/ShowBoardController.php', "<?php\nnamespace Intakt\\Sandbox\\Attributes;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n#[Route('%sandbox.board_path%', name: 'sandbox_show_board')]\nfinal class ShowBoardController\n{\n    public function __invoke(): void {}\n}\n");
        $sandbox->write('config/services/path.yaml', "parameters:\n    sandbox.board_path: '/configured-board'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testACommandOfAServiceWithANumericIdTaggedInConfigFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Sandbox/Config/PlainCommand.php', self::PLAIN_COMMAND);
        $sandbox->write('config/services/commands.yaml', "services:\n    '123':\n        class: Intakt\\Sandbox\\Config\\PlainCommand\n        tags: [{ name: console.command, command: 'sandbox:numeric' }]\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Command "sandbox:numeric" of service "123" (Intakt\Sandbox\Config\PlainCommand) is registered in config', $run->findingsOf('registration'));
    }

    public function testAConsoleThatFailsWhileItsAttributesAreReadNamesTheExitCodeAndTheFirstErrorLine(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\nif (in_array('debug:router', \$argv, true) && ini_get('auto_prepend_file')) {\n    fwrite(STDERR, \"attribute boot failed\\n\");\n    exit(5);\n}\necho in_array('debug:router', \$argv, true) ? '{}' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:router exited with 5: attribute boot failed', $run->findingsOf('registration'));
    }

    public function testAnAttributeRouteWithANumericNamePassesTheGateAndIsJudgedByTheNamingRule(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Sandbox/Attributes/ShowBoardController.php', "<?php\nnamespace Intakt\\Sandbox\\Attributes;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n#[Route('/board', name: '123')]\nfinal class ShowBoardController\n{\n    public function __invoke(): void {}\n}\n");

        $run = $sandbox->check('--only=registration,routes');

        self::assertTrue($run->passed('registration'), $run->output());
        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "123" is served by Intakt\Sandbox\Attributes\ShowBoardController, which is not in a UseCase/<Name>/ folder', $run->findingsOf('routes'));
    }

    public function testAConsoleThatExitsCleanlyWithoutARouteListNamesItsFirstErrorLine(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/console', "<?php\nfwrite(STDERR, \"router listing unavailable\\n\");\necho \"invalid listing\\n\";\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:router printed no route list in JSON, so the routes cannot be read: router listing unavailable', $run->findingsOf('registration'));
    }

    public function testRoutesAndCommandsRegisteredWithAttributesPassTheGate(): void
    {
        $run = $this->kernelSandbox()->check('--only=registration');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAVendorCommandTaggedInConfigPassesTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('config/services/vendor.yaml', "services:\n    sandbox.vendor_help:\n        class: Symfony\\Component\\Console\\Command\\HelpCommand\n        tags: [{ name: console.command, command: 'sandbox:help' }]\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConsoleThatCannotBootFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Kernel.php', "<?php\nthrow new RuntimeException('broken kernel');\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:router exited with 255', $run->findingsOf('registration'));
    }

    public function testAConsoleThatPrintsNoTaggedServiceListFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\necho in_array('debug:router', \$argv, true) ? '{}' : (in_array('--tag=console.command', \$argv, true) ? 'no services' : '{\"definitions\":{},\"aliases\":{}}');\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container printed no service list in JSON, so the services tagged console.command cannot be read', $run->findingsOf('registration'));
    }

    public function testAConsoleThatGivesNoAnswerAboutTheAttributesFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\nspl_autoload_register(static fn (string \$class) => throw new RuntimeException('autoload refused'));\necho in_array('debug:router', \$argv, true) ? '{\"sandbox_show_board\":{\"path\":\"/board\",\"defaults\":{\"_controller\":\"Intakt\\\\\\\\Sandbox\\\\\\\\Attributes\\\\\\\\ShowBoardController\"}}}' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('could not be read in the booted console', $run->findingsOf('registration'));
    }

    public function testATreeWithoutAConsoleFailsTheGate(): void
    {
        $run = $this->emptySandbox()->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('bin/console not found, so the routes and commands cannot be read', $run->findingsOf('registration'));
    }

    private function kernelSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('registration');
        // Because the fixture boots a real kernel, it borrows this repository's installed Symfony and adds only its own classes.
        $sandbox->write('vendor/autoload.php', '<?php $loader = require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\n\$loader->addPsr4('Intakt\\\\Sandbox\\\\', __DIR__.'/../src/Sandbox/');\n\nreturn \$loader;\n");
        // Because the kernel imports every file of these folders, an empty one keeps the import valid.
        $sandbox->write('config/routes/.keep', '');
        $sandbox->write('config/services/.keep', '');

        return $sandbox;
    }
}
