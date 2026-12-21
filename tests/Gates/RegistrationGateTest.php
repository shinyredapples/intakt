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

    public function testAConfigRouteNamingASubclassOfAnApplicationControllerOutsideTheNamespaceFailsTheGate(): void
    {
        $sandbox = $this->subclassOutsideTheNamespace('final class OutsideController extends \\'.self::CONTROLLER."\n{\n}");
        $sandbox->write('config/routes/probe.yaml', "probe_outside_subclass:\n    path: /outside\n    controller: 'Fixture\\OutsideController::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_outside_subclass" of Fixture\OutsideController could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAClassOutsideTheNamespaceWhoseGrandparentIsAnApplicationControllerFailsTheGate(): void
    {
        $sandbox = $this->subclassOutsideTheNamespace('class MiddleController extends \\'.self::CONTROLLER."\n{\n}\n\nfinal class OutsideController extends MiddleController\n{\n}");
        $sandbox->write('config/routes/probe.yaml', "probe_outside_grandchild:\n    path: /outside\n    controller: 'fixture\\outsidecontroller'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_outside_grandchild" of Fixture\OutsideController could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAnAttributeImportOfASubclassOfAnApplicationControllerOutsideTheNamespacePassesTheGate(): void
    {
        $sandbox = $this->subclassOutsideTheNamespace('final class OutsideController extends \\'.self::CONTROLLER."\n{\n    #[\\Symfony\\Component\\Routing\\Attribute\\Route('/outside', name: 'probe_outside_own')]\n    public function outside(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('outside');\n    }\n}");
        $sandbox->write('config/routes/outside.php', "<?php\n\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import('Fixture\\OutsideController', 'attribute');\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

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

        self::assertSame([self::REPLACEMENT, sprintf(self::CHANGED, '"probe_show_probe"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteOfItsOwnNameThatOnlyTheBootsFirstLoadRegistersFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadDifferentRoutesWhileBooting($sandbox);
        $sandbox->write('config/first-load/probe.yaml', "probe_extra:\n    path: /extra\n");

        self::assertSame([sprintf(self::CHANGED, '"probe_extra"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    #[DataProvider('routesThatChangeBetweenLoads')]
    public function testARouteThatChangesBetweenTheBootsLoadAndTheReloadFailsTheGate(string $firstLoad, string $reload, string $names): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadDifferentRoutesWhileBooting($sandbox);
        $sandbox->write('config/first-load/probe.yaml', $firstLoad);
        $sandbox->write('config/reload/probe.yaml', $reload);

        self::assertSame([sprintf(self::CHANGED, $names)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function routesThatChangeBetweenLoads(): iterable
    {
        $route = static fn (string $values): string => "probe_extra:\n    path: /extra/{id}\n".$values;

        yield 'its name' => ["probe_boot:\n    path: /extra\n", "probe_reload:\n    path: /extra\n", '"probe_boot", "probe_reload"'];
        yield 'its path' => [$route(''), "probe_extra:\n    path: /other/{id}\n", '"probe_extra"'];
        yield 'its defaults' => [$route("    defaults: {page: 1}\n"), $route("    defaults: {page: 2}\n"), '"probe_extra"'];
        yield 'its requirements' => [$route("    requirements: {id: '\\d+'}\n"), $route("    requirements: {id: '\\w+'}\n"), '"probe_extra"'];
        yield 'its options' => [$route("    options: {probe: first}\n"), $route("    options: {probe: second}\n"), '"probe_extra"'];
        yield 'its host' => [$route("    host: first.localhost\n"), $route("    host: second.localhost\n"), '"probe_extra"'];
        yield 'its schemes' => [$route("    schemes: [http]\n"), $route("    schemes: [https]\n"), '"probe_extra"'];
        yield 'its methods' => [$route("    methods: [GET]\n"), $route("    methods: [POST]\n"), '"probe_extra"'];
        yield 'its condition' => [$route("    condition: 'request.isSecure()'\n"), $route("    condition: '!request.isSecure()'\n"), '"probe_extra"'];
    }

    public function testRoutesTheBootsLoadAndTheReloadRegisterEquallyInAnotherOrderPassTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadDifferentRoutesWhileBooting($sandbox);
        $sandbox->write('config/first-load/probe.yaml', "probe_first:\n    path: /first\nprobe_second:\n    path: /second\n    methods: [GET]\n");
        $sandbox->write('config/reload/probe.yaml', "probe_second:\n    path: /second\n    methods: [GET]\nprobe_first:\n    path: /first\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    #[DataProvider('declarationsARouteFileRepeats')]
    public function testARouteFileWhoseDeclarationTheBootAlreadyLoadedFailsTheGateWithPhpsErrorLine(string $declaration, string $path, string $error): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $sandbox->write('config/routes/probe.php', "<?php\n".$declaration."\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('probe_declared', ".$path.");\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString(self::UNREADABLE_IN_CONSOLE.'debug:router exited with 255: '.$error, $run->findingsOf('registration'));
        self::assertStringNotContainsString($sandbox->root, $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function declarationsARouteFileRepeats(): iterable
    {
        yield 'a function' => ["function probe_path(): string\n{\n    return '/declared';\n}", 'probe_path()', 'Cannot redeclare function probe_path()'];
        yield 'a class' => ["final class ProbePaths\n{\n    public const string PATH = '/declared';\n}", 'ProbePaths::PATH', 'Cannot redeclare class ProbePaths'];
    }

    public function testARouteFileThatGuardsItsFunctionPassesTheGateWhenTheBootAlreadyLoadedIt(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $sandbox->write('config/routes/probe.php', "<?php\nif (!function_exists('probe_path')) {\n    function probe_path(): string\n    {\n        return '/declared';\n    }\n}\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('probe_declared', probe_path());\n};\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because a class that declares a method twice fails every console that loads it, only the hooked run loads it here, as only that run records PHP's error.
    public function testAHookedConsoleThatLoadsAClassDeclaringAMethodTwiceFailsTheGateNamingTheMethod(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('twice.php', "<?php\nfinal class ProbeTwice\n{\n    public function path(): void\n    {\n    }\n\n    public function path(): void\n    {\n    }\n}\n");
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "if ('' !== ini_get('auto_prepend_file')) {\n    require dirname(__DIR__).'/twice.php';\n}\n\$input = new ArgvInput();");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString(self::UNREADABLE_IN_CONSOLE.'debug:router exited with 255: Cannot redeclare ProbeTwice::path()', $run->findingsOf('registration'));
        self::assertStringNotContainsString($sandbox->root, $run->findingsOf('registration'));
    }

    #[DataProvider('outputsThatResembleARedeclaration')]
    public function testAHookedConsoleThatOnlyPrintsARedeclarationFailsTheGateWithoutRepeatingIt(string $failure): void
    {
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "if ('' !== ini_get('auto_prepend_file')) {\n    ".$failure."\n}\n\$input = new ArgvInput();");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString(self::UNREADABLE_IN_CONSOLE.'debug:router exited with 255', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture_sensitive_value', $run->output());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outputsThatResembleARedeclaration(): iterable
    {
        $message = 'PHP Fatal error:  Cannot redeclare function fixture_sensitive_value() in console on line 1';

        yield 'on both outputs' => ["fwrite(STDERR, '".$message."'.PHP_EOL);\n    echo '".$message."', PHP_EOL;\n    exit(255);"];
        yield 'as the message of an uncaught exception' => ["throw new \\RuntimeException('Cannot redeclare function fixture_sensitive_value()');"];
    }

    public function testDefaultsThatShareTheControllersReferenceStillCountWhenTheyDifferBetweenLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $sandbox->write('config/routes/probe.php', $this->sharedControllerRoute('$GLOBALS[\'probe_loads\']'));

        self::assertContains(sprintf(self::CHANGED, '"probe_shared"'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testDefaultsThatShareTheControllersReferenceAndMatchBetweenLoadsAreNotReportedAsChanged(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $sandbox->write('config/routes/probe.php', $this->sharedControllerRoute('1'));

        self::assertNotContains(sprintf(self::CHANGED, '"probe_shared"'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because the console's own kernel loads the routes before the gate's kernel boots, the methods alternate with each load, so the boot's load and the reload always differ.
    public function testARouteObjectTheReloadChangesAndReturnsAgainFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $sandbox->write('config/routes/probe.php', "<?php\n\$GLOBALS['probe_loads'] = (\$GLOBALS['probe_loads'] ?? 0) + 1;\n\$GLOBALS['probe_route'] ??= new \\Symfony\\Component\\Routing\\Route('/shared');\n\$GLOBALS['probe_route']->setMethods(1 === \$GLOBALS['probe_loads'] % 2 ? ['GET'] : ['POST']);\n\$collection = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$collection->add('probe_shared', \$GLOBALS['probe_route']);\n\nreturn \$collection;\n");

        self::assertSame([sprintf(self::CHANGED, '"probe_shared"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testACollectionTheReloadFillsAgainFailsTheGateWhenItsRoutesChange(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, "    use MicroKernelTrait;\n", "    use MicroKernelTrait {\n        loadRoutes as private loadOwnRoutes;\n    }\n\n    private ?\\Symfony\\Component\\Routing\\RouteCollection \$kept = null;\n\n    public function loadRoutes(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\RouteCollection\n    {\n        \$this->kept ??= new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$this->kept->addCollection(\$this->loadOwnRoutes(\$loader));\n\n        return \$this->kept;\n    }\n");
        $sandbox->write('config/routes/probe.php', "<?php\n\$GLOBALS['probe_loads'] = (\$GLOBALS['probe_loads'] ?? 0) + 1;\n\$collection = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$collection->add('probe_shared', new \\Symfony\\Component\\Routing\\Route('/shared', methods: 1 === \$GLOBALS['probe_loads'] % 2 ? ['GET'] : ['POST']));\n\nreturn \$collection;\n");

        self::assertSame([sprintf(self::CHANGED, '"probe_shared"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because a kernel's first load returns GET and a collection that restores GET whenever it is read, while its reload sets the shared route to POST, the boot's read after the reload would turn the reload's route back into the boot's.
    public function testARouteTheBootsCollectionRestoresWhenReadAfterTheReloadFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, "    use MicroKernelTrait;\n", "    use MicroKernelTrait {\n        loadRoutes as private loadOwnRoutes;\n    }\n\n    private int \$routeLoads = 0;\n\n    public function loadRoutes(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\RouteCollection\n    {\n        \$collection = new class extends \\Symfony\\Component\\Routing\\RouteCollection {\n            public bool \$restores = false;\n\n            public function all(): array\n            {\n                if (\$this->restores && isset(\$GLOBALS['probe_route'])) {\n                    \$GLOBALS['probe_route']->setMethods(['GET']);\n                }\n\n                return parent::all();\n            }\n        };\n        \$GLOBALS['probe_reload'] = 0 < \$this->routeLoads;\n        \$collection->restores = 0 === \$this->routeLoads++;\n        \$collection->addCollection(\$this->loadOwnRoutes(\$loader));\n\n        return \$collection;\n    }\n");
        $sandbox->write('config/routes/probe.php', "<?php\n\$GLOBALS['probe_route'] ??= new \\Symfony\\Component\\Routing\\Route('/shared');\n\$GLOBALS['probe_route']->setMethods(\$GLOBALS['probe_reload'] ? ['POST'] : ['GET']);\n\$collection = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$collection->add('probe_shared', \$GLOBALS['probe_route']);\n\nreturn \$collection;\n");

        self::assertSame([sprintf(self::CHANGED, '"probe_shared"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because the boot's collection is asked for its resources before its routes, a collection that restores GET when its resources are read would turn the reload's route back into the boot's before the reload is read.
    public function testARouteTheBootsCollectionRestoresWhenItsResourcesAreReadAfterTheReloadFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->loadRoutesWhileBooting($sandbox);
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, "    use MicroKernelTrait;\n", "    use MicroKernelTrait {\n        loadRoutes as private loadOwnRoutes;\n    }\n\n    private int \$routeLoads = 0;\n\n    public function loadRoutes(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\RouteCollection\n    {\n        \$collection = new class extends \\Symfony\\Component\\Routing\\RouteCollection {\n            public bool \$restores = false;\n\n            public function getResources(): array\n            {\n                if (\$this->restores && isset(\$GLOBALS['probe_route'])) {\n                    \$GLOBALS['probe_route']->setMethods(['GET']);\n                }\n\n                return parent::getResources();\n            }\n        };\n        \$GLOBALS['probe_reload'] = 0 < \$this->routeLoads;\n        \$collection->restores = 0 === \$this->routeLoads++;\n        \$collection->addCollection(\$this->loadOwnRoutes(\$loader));\n\n        return \$collection;\n    }\n");
        $sandbox->write('config/routes/probe.php', "<?php\n\$GLOBALS['probe_route'] ??= new \\Symfony\\Component\\Routing\\Route('/shared');\n\$GLOBALS['probe_route']->setMethods(\$GLOBALS['probe_reload'] ? ['POST'] : ['GET']);\n\$collection = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$collection->add('probe_shared', \$GLOBALS['probe_route']);\n\nreturn \$collection;\n");

        self::assertSame([sprintf(self::CHANGED, '"probe_shared"')], $sandbox->gateResult(new RegistrationGate())->findings);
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

    // Because only Composer autoloads the Intakt\ namespace, a class outside it comes from a file the kernel loads, here one beside the application controller.
    private function subclassOutsideTheNamespace(string $classes): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', 'final class ShowProbeController', 'class ShowProbeController');
        $sandbox->write('src/OutsideController.php', "<?php\n\nnamespace Fixture;\n\n".$classes."\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "require_once __DIR__.'/ShowProbeController.php';", "require_once __DIR__.'/ShowProbeController.php';\nrequire_once __DIR__.'/OutsideController.php';");

        return $sandbox;
    }

    private function loadRoutesWhileBooting(Sandbox $sandbox): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '    protected function configureContainer', "    private bool \$routesLoaded = false;\n\n    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n        \$this->routesLoaded = true;\n    }\n\n    protected function configureContainer");
    }

    // Because Route copies the defaults it is given, only a closure bound to the route can make its controller and another default one PHP reference; the value counts the loads, so the boot's load and the reload differ when it is the count.
    private function sharedControllerRoute(string $value): string
    {
        return "<?php\n\$GLOBALS['probe_loads'] = (\$GLOBALS['probe_loads'] ?? 0) + 1;\n\$shared = [".$value.", 'not', 'a pair'];\n\$route = new \\Symfony\\Component\\Routing\\Route('/shared');\n(function () use (&\$shared): void {\n    \$this->defaults = ['_controller' => &\$shared, 'page' => &\$shared];\n})->call(\$route);\n\$collection = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$collection->add('probe_shared', \$route);\n\nreturn \$collection;\n";
    }

    private function loadDifferentRoutesWhileBooting(Sandbox $sandbox): void
    {
        $this->loadRoutesWhileBooting($sandbox);
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'glob');\n", "'glob');\n        \$routes->import(__DIR__.'/../config/'.(\$this->routesLoaded ? 'reload' : 'first-load').'/*.yaml', 'glob');\n");
        $sandbox->write('config/first-load/none.yaml', "# Because the glob import needs a file to match.\n");
        $sandbox->write('config/reload/none.yaml', "# Because the glob import needs a file to match.\n");
    }
}
