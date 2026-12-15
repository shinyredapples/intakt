<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\ConsoleErrors;
use Intakt\Gates\Registration\CommandDefinitions;
use Intakt\Gates\Registration\CommandsRegisteredByAttribute;
use Intakt\Gates\Registration\CommandsUseTheirAttribute;
use Intakt\Gates\RegistrationGate;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RegistrationGate::class)]
#[CoversClass(RoutesUseTheirAttributes::class)]
#[CoversClass(CommandsRegisteredByAttribute::class)]
#[CoversClass(CommandDefinitions::class)]
#[CoversClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateTest extends RegistrationGateTestCase
{
    private const string UNREADABLE_IN_CONSOLE = 'the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: ';

    public function testRoutesRegisteredWithTheRouteAttributePassTheGate(): void
    {
        $run = $this->attributeSandbox()->check('--only=registration');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('registration'), $run->output());
    }

    #[DataProvider('routesThatAreNoUtf8')]
    public function testARouteThatIsNoUtf8FailsTheGate(string $name, string $controller): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add(".$name.", '/bytes')->defaults(['_controller' => ".$controller."]);\n};\n");

        self::assertStringContainsString(self::UNREADABLE_IN_CONSOLE.'debug:router exited with 255', $sandbox->check('--only=registration')->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routesThatAreNoUtf8(): iterable
    {
        yield 'its name' => ['"probe_\xFF"', "'strlen'"];
        yield 'its controller' => ["'probe_bytes'", '"strlen\xFF"'];
        yield 'the class of its controller' => ["'probe_bytes'", '["Vendor\\\\Endpoint\xFF", "raw"]'];
    }

    public function testARouteWithoutAControllerPassesTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_none:\n    path: /none\n");

        self::assertTrue($sandbox->check('--only=registration')->passed('registration'));
    }

    // Because Symfony's own router and its route listing both walk every default, only the routing component's router, with no attribute route left to read, brings such a default to the gate's own listing.
    public function testARouteWhoseOtherDefaultHoldsItselfBehindTheRoutingComponentsRouterPassesTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.router', \\Symfony\\Component\\Routing\\Router::class)->factory([self::class, 'componentRouter'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('routing.loader')]);\n        \$container->services()->alias('router', 'fixture.router')->public();");
        $this->replaceIn($kernel, '    protected function configureContainer', "    public static function componentRouter(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\Router\n    {\n        return new \\Symfony\\Component\\Routing\\Router(new \\Symfony\\Component\\Routing\\Loader\\ClosureLoader(), static fn (): \\Symfony\\Component\\Routing\\RouteCollection => \$loader->load('kernel::loadRoutes', 'service'));\n    }\n\n    protected function configureContainer");
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$tree = [];\n    \$tree['self'] = &\$tree;\n    \$routes->add('probe_recursive', '/recursive')->defaults(['tree' => \$tree]);\n};\n");
        $this->importControllerWith($sandbox, '');

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testConfigRoutesWithoutAControllerThatReplaceBothAttributeRoutesFailTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\nprobe_show_probe_raw:\n    path: /probe/raw\n");

        self::assertSame([self::REPLACEMENT, str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::REPLACEMENT)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteWithoutAControllerOnlyTheBootsFirstLoadRegistersFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '    protected function configureContainer', "    private bool \$routesLoaded = false;\n\n    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n        \$this->routesLoaded = true;\n    }\n\n    protected function configureContainer");
        $this->replaceIn($kernel, "'glob');\n", "'glob');\n        if (!\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/../config/first-load/*.yaml', 'glob');\n        }\n");
        $sandbox->write('config/first-load/probe.yaml', "probe_show_probe:\n    path: /probe\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testRoutesThatNameNoControllerAreListedAndCheckedInTheTwoRunsThatReadTheImports(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/probe.yaml', "probe_none:\n    path: /none\n");
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "file_put_contents(dirname(__DIR__).'/console-runs.log', implode(' ', \$argv).\"\\n\", FILE_APPEND);\n\$input = new ArgvInput();");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
        self::assertSame(2, substr_count((string) file_get_contents($sandbox->root.'/console-runs.log'), ' debug:router --help '));
        self::assertSame(2, substr_count((string) file_get_contents($sandbox->root.'/console-runs.log'), ' debug:router '));
    }

    public function testAConfigRouteNamingAServiceTheListingHidesWhoseFactoryThrowsFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", "throw new \\RuntimeException('password=fixture-sensitive-value');");
        $sandbox->write('config/routes/probe.yaml', "probe_hidden:\n    path: /hidden\n    controller: probe.hidden::raw\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('a controller service a route names cannot be built: RuntimeException', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->output());
    }

    #[DataProvider('failuresThatHoldASecret')]
    public function testWhatAFailingFactorySaysNeverReachesTheOutputOfTheGate(string $factoryBody, string $finding): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.failure', \\stdClass::class)->factory([self::class, 'makeController'])", $factoryBody);
        $sandbox->write('config/routes/probe.yaml', "probe_failure:\n    path: /failure\n    controller: probe.failure\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->output());
        self::assertStringNotContainsString($sandbox->root.'/src', $run->output());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failuresThatHoldASecret(): iterable
    {
        yield 'a message' => ["throw new \\RuntimeException('password=fixture-sensitive-value');", 'a controller service a route names cannot be built: RuntimeException'];
        yield 'the message of a previous error' => ["throw new \\LogicException('outer', 0, new \\RuntimeException('password=fixture-sensitive-value'));", 'a controller service a route names cannot be built: LogicException'];
        yield 'an anonymous class, whose name holds its path' => ["throw new class('password=fixture-sensitive-value') extends \\RuntimeException {};", 'a controller service a route names cannot be built: RuntimeException@anonymous'];
        yield 'a warning before the error' => ["trigger_error('password=fixture-sensitive-value', E_USER_WARNING); throw new \\RuntimeException('failed');", 'cannot be told: '];
        yield 'the error output of a factory that ends the console' => ["fwrite(STDERR, 'password=fixture-sensitive-value'); exit(1);", 'the console run that looks them up and builds them failed'];
    }

    public function testAConfigRouteNamingAServiceWhoseFactoryThrowsFailsTheGateWithTheClassOfItsError(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $source = str_replace('$container->services()->set(', "\$container->services()->set('probe.broken', 'Fixture\\Kernel')->factory([self::class, 'makeController'])->public();\n        \$container->services()->set(", (string) file_get_contents($kernel));
        $factory = "public static function makeController(): never\n    {\n        throw new \\RuntimeException('factory broke: fixture error');\n    }\n\n    protected function configureRoutes";
        $sandbox->write('src/Kernel.php', str_replace('protected function configureRoutes', $factory, $source));
        $sandbox->write('config/routes/probe.yaml', "probe_broken:\n    path: /broken\n    controller: probe.broken\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('the controller services that routes name could not be built in the booted console, so the class each serves cannot be told: a controller service a route names cannot be built: RuntimeException', $run->findingsOf('registration'));
        self::assertStringNotContainsString('probe.broken', $run->output());
    }

    public function testAConsoleWhoseAttributeReadingBootFailsFailsTheGateWithoutRepeatingItsErrorOutput(): void
    {
        $sandbox = $this->routeSandbox();
        $console = $sandbox->root.'/bin/console';
        $failWhenHooked = "if ('' !== ini_get('auto_prepend_file')) {\n    fwrite(STDERR, \"attribute boot failed: fixture error\\n\");\n    exit(1);\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failWhenHooked, (string) file_get_contents($console)));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString(self::UNREADABLE_IN_CONSOLE.'debug:router exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture error', $run->findingsOf('registration'));
    }

    public function testAConsoleThatDoesNotBootFailsTheGateByItsExitCodeAlone(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('src/Kernel.php', "<?php\nfwrite(STDERR, \"kernel broke: no bundle\\n\");\nexit(1);\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('kernel broke', $run->findingsOf('registration'));
    }

    public function testAConsoleThatPrintsNoJsonFailsTheGateWithoutItsErrorLine(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('bin/console', "<?php\nfwrite(STDERR, \"boom: kernel broke\\n\");\necho 'not json';\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container printed no service list in JSON, so the services cannot be read', $run->findingsOf('registration'));
        self::assertStringNotContainsString('boom', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function failingListings(): iterable
    {
        yield 'a route listing that fails' => ['debug:router', 1, 'debug:router exited with 1'];
        yield 'a service listing that prints no JSON' => ['debug:container', 0, 'debug:container printed no service list in JSON, so the services cannot be read'];
    }

    #[DataProvider('failingListings')]
    public function testAListingThatFailsRepeatsNothingTheChangesCodeWroteToTheErrorOutput(string $command, int $exit, string $finding): void
    {
        $sandbox = $this->routeSandbox();
        $console = (string) file_get_contents($sandbox->root.'/bin/console');
        $failure = "if (in_array('{$command}', \$argv, true)) {\n    fwrite(STDERR, \"configuration value: fixture-sensitive-value\\n\");\n    exit({$exit});\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failure, $console));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->findingsOf('registration'));
    }

    public function testAnAttributeScanThatFailsRepeatsNothingTheChangesCodeWroteToTheErrorOutput(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $sandbox->write('src/Kernel.php', $kernel."\nspl_autoload_register(static function (string \$class): void {\n    if ('Fixture\\\\UnavailableController' === \$class) {\n        fwrite(STDERR, \"configuration value: fixture-sensitive-value\\n\");\n        throw new \\RuntimeException('autoload failed');\n    }\n});\n");
        $sandbox->write('config/routes/diagnostic.yaml', "diagnostic:\n    path: /diagnostic\n    controller: 'Fixture\\UnavailableController'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('could not be read', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->findingsOf('registration'));
    }

    public function testAConsoleWhoseAttributeRoutesCannotBeReadFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('bin/console', "<?php\nspl_autoload_register(static fn (string \$class) => throw new RuntimeException('autoload refused'));\necho in_array('debug:router', \$argv, true) ? '{\"probe\":{\"path\":\"/probe\",\"defaults\":{\"_controller\":\"Intakt\\\\\\\\Core\\\\\\\\Probe\\\\\\\\UseCase\\\\\\\\ShowProbe\\\\\\\\ShowProbeController\"}}}' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('the #[Route] attributes of the controllers could not be read in the booted console', $run->findingsOf('registration'));
    }

    public function testATreeWithoutAConsoleFailsTheGate(): void
    {
        $run = $this->emptySandbox()->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('bin/console not found', $run->findingsOf('registration'));
    }
}
