<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\ConsoleErrors;
use Intakt\Gates\Mode;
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
use Symfony\Component\HttpFoundation\Response;

#[CoversClass(RegistrationGate::class)]
#[CoversClass(RoutesUseTheirAttributes::class)]
#[CoversClass(CommandsRegisteredByAttribute::class)]
#[CoversClass(CommandDefinitions::class)]
#[CoversClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateTest extends SandboxTestCase
{
    private const string CONTROLLER = 'Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController';
    private const string ENDPOINT = 'Intakt\Core\Probe\UseCase\ShowProbe\Endpoint';
    private const string MARKER = 'markeroftheenvironment';
    private const string UNOBSERVED = 'Routes of '.self::CONTROLLER.' were loaded past the attribute loaders the gate watches, so a config route that replaces one of them cannot be told apart: import the class with the "attribute" type.';
    private const string REPLACEMENT = 'Route "probe_show_probe" replaces an attribute route of the same name: a route registered in config may not replace one an attribute import loaded, whatever it repeats or changes. Remove the route from config, or give it a name of its own and declare #[Route] on its controller method.';
    private const string LOST = 'Attribute route "probe_show_probe" was replaced, and the gate cannot tell the final name of the route in its place, so that route cannot be judged: a route registered in config may not replace one an attribute import loaded. Remove the route from config, or give it a name of its own and declare #[Route] on its controller method.';
    private const string PREFIXED_IMPORT = "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n    name_prefix: p_\n";

    public function testRoutesRegisteredWithTheRouteAttributePassTheGate(): void
    {
        $run = $this->attributeSandbox()->check('--only=registration');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testARouteOfAnApplicationClassRegisteredInYamlFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_yaml:\n    path: /from-yaml\n    controller: ".self::CONTROLLER."\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_yaml" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testTheFindingOfAConfigRouteNamesTheRuleAndTheAttributeToDeclare(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_yaml:\n    path: /from-yaml\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_yaml" of '.self::CONTROLLER.' could not be verified as an attribute route: no #[Route] of a class an attribute import loaded declares its name, path and method. If config registers the route, remove it there and declare #[Route(name: \'probe_by_yaml\')] on the controller method; if a factory returns this class, register the class itself as a controller with #[Route].'], $result->findings);
    }

    public function testARouteOfAnApplicationClassRegisteredInPhpConfigFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_by_php', '/from-php')->controller('".self::CONTROLLER."::raw');\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_php" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteWithAnAttributeRoutesNameAndPathButAnotherMethodFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."::raw\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteAtTheBareAttributePathThatReplacesARouteOfAPrefixedImportFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->prefix('/prefixed');");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertContains(self::REPLACEMENT, $result->findings);
    }

    #[DataProvider('replacementsThatChangeOnlyADefault')]
    public function testAConfigRouteThatReplacesAnAttributeRouteChangingOnlyADefaultFailsTheGate(string $file, string $routes): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write($file, $routes);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REPLACEMENT], $result->findings);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function replacementsThatChangeOnlyADefault(): iterable
    {
        yield 'YAML' => ['config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n"];
        yield 'PHP' => ['config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('probe_show_probe', '/probe')->controller('".self::CONTROLLER."')->defaults(['source' => 'config']);\n};\n"];
        yield 'YAML repeating the attribute exactly' => ['config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n"];
    }

    public function testAConfigRouteWithAVendorControllerThatReplacesAnAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REPLACEMENT], $result->findings);
    }

    public function testAConfigRouteThatReplacesAnAttributeRouteBehindTheRoutingComponentsRouterFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.router', \\Symfony\\Component\\Routing\\Router::class)->factory([self::class, 'componentRouter'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('routing.loader')]);\n        \$container->services()->alias('router', 'fixture.router')->public();");
        $this->replaceIn($kernel, '    protected function configureContainer', "    public static function componentRouter(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\Router\n    {\n        return new \\Symfony\\Component\\Routing\\Router(new \\Symfony\\Component\\Routing\\Loader\\ClosureLoader(), static fn (): \\Symfony\\Component\\Routing\\RouteCollection => \$loader->load('kernel::loadRoutes', 'service'));\n    }\n\n    protected function configureContainer");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REPLACEMENT], $result->findings);
    }

    #[DataProvider('firstLoadReplacementsThatChangeAValue')]
    public function testAConfigRouteOnlyTheBootsFirstLoadRegistersThatChangesAValueOfTheAttributeRouteFailsTheGate(string $change): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n".$change);

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function firstLoadReplacementsThatChangeAValue(): iterable
    {
        yield 'its methods' => ["    methods: [POST]\n"];
        yield 'its requirements' => ["    requirements: {id: '\\d+'}\n"];
        yield 'its condition' => ["    condition: \"request.headers.get('X-Probe') == 'config'\"\n"];
        yield 'its defaults' => ["    defaults: {source: config}\n"];
    }

    public function testAConfigRouteOnlyTheBootsFirstLoadRegistersWithAnObjectControllerFailsAsUnnamed(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('probe_show_probe', '/probe')->controller(new \\".self::CONTROLLER."());\n};\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('Route "probe_show_probe" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method', $findings[0]);
    }

    public function testAConfigRouteOnlyTheBootsFirstLoadRegistersWithAVendorControllerFailsTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnExactRepeatOfAnAttributeRouteOnlyTheBootsFirstLoadRegistersPassesTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testARepeatOfAnAttributeRouteOnlyTheBootsFirstLoadRegistersUnderAnotherPriorityFailsTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.php', "<?php\n\$repeat = \$loader->import(__DIR__.'/../repeat/probe.yaml');\n\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$routes->add('probe_show_probe', \$repeat->get('probe_show_probe'), -10);\n\nreturn \$routes;\n");
        $sandbox->write('config/repeat/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnExactRepeatOfAnAttributeRouteThatTheReloadRegistersAgainFailsTheGateWhenBootLoadsRoutes(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', '');
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteOnlyTheReloadRegistersFailsTheGateEvenWhileTheBootServesTheAttributeRoute(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', '');
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "        if (!\$this->routesLoaded) {\n", "        if (\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/../config/later-load/*.yaml', 'glob');\n        }\n        if (!\$this->routesLoaded) {\n");
        $sandbox->write('config/later-load/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAClassOnlyTheBootsFirstLoadImportsFailsTheGateAsUnobserved(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "        \$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n", '');

        self::assertContains(self::UNOBSERVED, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testRoutesOfAnAttributeImportThatReachesNoWrappedLoaderCountAsConfigured(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importThroughOwnLoader($sandbox, '');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(3, $result->findings);
        self::assertStringStartsWith('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $result->findings[0]);
        self::assertSame(self::UNOBSERVED, $result->findings[2]);
    }

    public function testAVendorReplacementOfARouteAnAttributeImportPastTheWrappedLoadersLoadedFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importThroughOwnLoader($sandbox, "\$routes->remove('probe_show_probe_raw');\n\n        ");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::UNOBSERVED], $result->findings);
    }

    public function testAVendorRouteALoaderOutsideSymfonyReturnsUnderAnAttributeRoutesNameFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/probe', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        return \$routes;");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteALoaderOutsideSymfonyMergesIntoAnAttributeImportChangingOnlyADefaultFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$configured = \$this->import(__DIR__.'/../config/replacement.yaml', 'yaml');\n        foreach (\$routes->all() as \$name => \$route) {\n            if (null === \$configured->get(\$name)) {\n                \$configured->add(\$name, \$route);\n            }\n        }\n\n        return \$configured;");
        $sandbox->write('config/replacement.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[0]);
    }

    #[DataProvider('attributeLoaderSubclassesThatMerge')]
    public function testAConfigRouteAnAttributeLoaderSubclassMergesIntoItsImportChangingOnlyADefaultFailsTheGate(string $service, string $declaration, ?string $loaderFile = null): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        if (null !== $loaderFile) {
            $sandbox->write('src/MergingLoader.php', $loaderFile);
        }
        $this->importControllerWith($sandbox, "\$routes->import('".self::CONTROLLER."', 'attribute');");
        $this->replaceIn($kernel, '->public();', "->public();\n        ".$service);
        $this->replaceIn($kernel, 'final class Kernel', $declaration."\n\nfinal class Kernel");
        $sandbox->write('config/replacement.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(self::UNOBSERVED, $findings);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function attributeLoaderSubclassesThatMerge(): iterable
    {
        $body = "extends \\Symfony\\Component\\Routing\\Loader\\AttributeClassLoader\n{\n    public function load(mixed \$class, ?string \$type = null): \\Symfony\\Component\\Routing\\RouteCollection\n    {\n        \$routes = parent::load(\$class, \$type);\n        \$routes->addCollection(new \\Symfony\\Component\\Routing\\Loader\\YamlFileLoader(new \\Symfony\\Component\\Config\\FileLocator(__DIR__.'/../config'))->load('replacement.yaml'));\n\n        return \$routes;\n    }\n\n    protected function configureRoute(\\Symfony\\Component\\Routing\\Route \$route, \\ReflectionClass \$class, \\ReflectionMethod \$method, object \$attr): void\n    {\n        \$route->setDefault('_controller', \$class->getName().'::'.\$method->getName());\n    }\n}";

        yield 'a named class' => ["\$container->services()->set(MergingLoader::class)->tag('routing.loader', ['priority' => 100]);", 'final class MergingLoader '.$body];
        yield 'an anonymous class under its Symfony parent\'s name' => ["\$container->services()->set('fixture.merging_loader', \\Symfony\\Component\\Routing\\Loader\\AttributeClassLoader::class)->factory([MergingLoader::class, 'create'])->tag('routing.loader', ['priority' => 100]);", "final class MergingLoader\n{\n    public static function create(): \\Symfony\\Component\\Routing\\Loader\\AttributeClassLoader\n    {\n        return new class ".str_replace("\n", "\n        ", $body).";\n    }\n}"];
        yield 'a named class the application declares under the Symfony namespace' => ["\$container->services()->set(\\Symfony\\Fixture\\MergingLoader::class)->tag('routing.loader', ['priority' => 100]);", "require_once __DIR__.'/MergingLoader.php';", "<?php\n\nnamespace Symfony\\Fixture;\n\nfinal class MergingLoader ".$body."\n"];
    }

    public function testAVendorRouteALoaderOutsideSymfonyLoadedThatNoConfigRouteReplacesPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importThroughOwnLoader($sandbox, "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->add('own_redirect', new \\Symfony\\Component\\Routing\\Route('/own', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        ");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    #[DataProvider('secondImportsOfTheController')]
    public function testASecondImportOfTheSameControllerThatReplacesNoConfigRoutePassesTheGate(string $routes): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', $routes);

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secondImportsOfTheController(): iterable
    {
        yield 'the file' => ["probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n"];
        yield 'the class' => ["probe_import:\n    resource: '".self::CONTROLLER."'\n    type: attribute\n"];
        yield 'after a config route the import replaces' => ["probe_show_probe:\n    path: /config-only\n    controller: ".self::CONTROLLER."::raw\nprobe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n"];
    }

    public function testConfigRoutesWithoutAControllerThatReplaceBothAttributeRoutesFailTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\nprobe_show_probe_raw:\n    path: /probe/raw\n");

        self::assertSame([self::REPLACEMENT, str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::REPLACEMENT)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteWithoutAControllerOnlyTheBootsFirstLoadRegistersFailsTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteUnderThePrefixedNameOfARouteOfANamePrefixedImportFailsTheGateAsAReplacement(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/probe.yaml', self::PREFIXED_IMPORT."p_probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        self::assertContains(str_replace('"probe_show_probe"', '"p_probe_show_probe"', self::REPLACEMENT), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteAtTheBareNameOfARouteOfANamePrefixedImportIsNoReplacement(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/probe.yaml', self::PREFIXED_IMPORT."probe_show_probe:\n    path: /elsewhere\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /probe}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(2, $findings, implode("\n", $findings));
        self::assertStringStartsWith('Route "p_probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[0]);
        self::assertStringStartsWith('Route "p_probe_show_probe_raw" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[1]);
    }

    public function testConfigRoutesWithoutAControllerThatReplaceBothRoutesInsideAnImportWithANamePrefixFailTheGateAsLost(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /probe\nprobe_show_probe_raw:\n    path: /probe/raw\n");

        self::assertSame([self::LOST, str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::LOST)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testConfigRoutesThatReplaceBothRoutesInsideAnImportWithANamePrefixBeforeABareImportFailTheGateAsLost(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/routes/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /probe\nprobe_show_probe_raw:\n    path: /probe/raw\n");

        self::assertSame([self::LOST, str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::LOST)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteThatReplacesARouteInsideAnImportWithANamePrefixFailsTheGateUnderItsPrefixedName(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/../config/nested/probe.yaml')->namePrefix('p_');");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /probe\n");

        self::assertContains(str_replace('"probe_show_probe"', '"p_probe_show_probe"', self::REPLACEMENT), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testConfigRoutesWithoutAControllerThatReplaceAPrefixedImportOnlyTheBootsFirstLoadRegistersFailTheGateAsLost(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', self::PREFIXED_IMPORT."p_probe_show_probe:\n    path: /probe\np_probe_show_probe_raw:\n    path: /probe/raw\n");

        self::assertSame([str_replace('"probe_show_probe"', '"p_probe_show_probe"', self::LOST), str_replace('"probe_show_probe"', '"p_probe_show_probe_raw"', self::LOST)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testASecondImportOfTheSameControllerUnderTheSameNamePrefixReportsNoReplacementOfARouteAtTheBareName(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/probe.yaml', self::PREFIXED_IMPORT.str_replace('probe_import:', 'probe_import_again:', self::PREFIXED_IMPORT)."probe_show_probe:\n    path: /elsewhere\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /probe}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(2, $findings, implode("\n", $findings));
        self::assertStringStartsWith('Route "p_probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[0]);
        self::assertStringStartsWith('Route "p_probe_show_probe_raw" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[1]);
    }

    public function testConfigRoutesWithoutAControllerThatReplaceAnImportTheBootsFirstLoadPrefixesFromTheSameFilesFailTheGateAsLost(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->loadRoutesInBoot($sandbox);
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix(\$this->routesLoaded ? '' : 'p_');\n        if (!\$this->routesLoaded) {\n            \$routes->add('p_probe_show_probe', '/probe');\n            \$routes->add('p_probe_show_probe_raw', '/probe/raw');\n        }");

        self::assertSame([str_replace('"probe_show_probe"', '"p_probe_show_probe"', self::LOST), str_replace('"probe_show_probe"', '"p_probe_show_probe_raw"', self::LOST), self::LOST, str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::LOST)], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testASecondImportOfTheSameControllerUnderAnEnclosingNamePrefixReportsNoReplacementOfARouteAtTheBareName(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/nested.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_import_again:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n");
        $sandbox->write('config/routes/vendor.yaml', "probe_show_probe:\n    path: /elsewhere\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /probe}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertNotContains(self::REPLACEMENT, $findings, implode("\n", $findings));
        self::assertContains(self::LOST, $findings, implode("\n", $findings));
    }

    public function testAnAttributeRouteThatDeclaresANullCanonicalRoutePassesTheGateWhenBootLoadsRoutes(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->loadRoutesInBoot($sandbox);
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe'", "name: 'probe_show_probe', defaults: ['_canonical_route' => null]");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testConfigRoutesWithoutAControllerThatReplaceAnImportOnlyTheBootPrefixesFailTheGateWhenTheReloadRepeatsThem(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->loadRoutesInBoot($sandbox);
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix(\$this->routesLoaded ? '' : 'p_');\n        \$routes->add('p_probe_show_probe', '/probe');\n        \$routes->add('p_probe_show_probe_raw', '/probe/raw');");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(self::LOST, $findings, implode("\n", $findings));
        self::assertContains(str_replace('"probe_show_probe"', '"probe_show_probe_raw"', self::LOST), $findings, implode("\n", $findings));
    }

    public function testConfigRoutesWithoutAControllerThatReplaceAnImportOnlyTheBootAddsBesideTheBareOneFailTheGateWhenTheReloadRepeatsThem(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->loadRoutesInBoot($sandbox);
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        if (!\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix('p_');\n        }\n        \$routes->add('p_probe_show_probe', '/probe');\n        \$routes->add('p_probe_show_probe_raw', '/probe/raw');");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(str_replace('"probe_show_probe"', '"p_probe_show_probe"', self::LOST), $findings, implode("\n", $findings));
        self::assertContains(str_replace('"probe_show_probe"', '"p_probe_show_probe_raw"', self::LOST), $findings, implode("\n", $findings));
    }

    public function testAVendorRouteUnderTheNameOfAnAttributeRouteThatConfigAlsoAddsUnderASecondNameFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$routes = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes->add('probe_alias', \$routes->get('probe_show_probe'));\n        \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/probe', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        return \$routes;");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(self::REPLACEMENT, $findings, implode("\n", $findings));
    }

    public function testAVendorRouteThatDisplacesAnAttributeRouteWhoseSiblingConfigAlsoAddsUnderASecondNameFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$routes = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/probe', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n        \$routes->add('archive_probe_show_probe_raw', \$routes->get('probe_show_probe_raw'));\n\n        return \$routes;");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(self::REPLACEMENT, $findings, implode("\n", $findings));
    }

    #[DataProvider('markersTheHookDidNotWrite')]
    public function testAVendorRouteUnderTheNameOfAnAttributeRouteWithAMarkerTheHookDidNotWriteThatConfigAlsoAddsUnderASecondNameFailsTheGate(string $attribute, string $defaults): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe'", "name: 'probe_show_probe'".$attribute);
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$routes = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');".$defaults."\n        \$routes->add('probe_alias', \$routes->get('probe_show_probe'));\n        \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/probe', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        return \$routes;");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(self::LOST, $findings, implode("\n", $findings));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function markersTheHookDidNotWrite(): iterable
    {
        yield 'a canonical route the attribute declares' => [", defaults: ['_canonical_route' => 'probe_show_probe']", ''];
        yield 'a canonical route import defaults overwrite' => ['', "\n        \$routes->addDefaults(['_canonical_route' => 'other_probe_show_probe']);"];
    }

    #[DataProvider('importDefaultsThatSetTheCanonicalRoute')]
    public function testAnImportDefaultThatSetsTheCanonicalRouteCannotHideAReplacement(string $import, string $expected): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe_raw'", "name: 'probe_show_probe_raw', env: 'dev'");
        $this->importControllerWith($sandbox, $import);

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains($expected, $findings, implode("\n", $findings));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function importDefaultsThatSetTheCanonicalRoute(): iterable
    {
        yield 'a prefixed replacement without a controller' => ["\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix('p_')->defaults(['_canonical_route' => 'other_probe_show_probe']);\n        \$routes->add('p_probe_show_probe', '/probe');", self::LOST];
        yield 'a bare replacement with a vendor controller' => ["\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->defaults(['_canonical_route' => 'other_probe_show_probe']);\n        \$routes->add('probe_show_probe', '/probe')->controller('Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction');", self::LOST];
    }

    #[DataProvider('copiesOfAnAttributeNobodyImports')]
    public function testAConfigRouteThatCopiesAnAttributeNobodyImportsFailsTheGate(string $import, string $file, string $routes): void
    {
        $sandbox = $this->attributeSandbox();
        $this->importControllerWith($sandbox, $import);
        $sandbox->write($file, $routes);

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function copiesOfAnAttributeNobodyImports(): iterable
    {
        $yaml = "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n";

        yield 'no import' => ['', 'config/routes/probe.yaml', $yaml];
        yield 'no import and a service ID' => ['', 'config/routes/probe.yaml', str_replace(self::CONTROLLER, 'probe.show', $yaml)];
        yield 'no import and PHP config' => ['', 'config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('probe_show_probe', '/probe')->controller('".self::CONTROLLER."');\n};\n"];
        yield 'an import for another environment' => ['', 'config/routes/probe.yaml', $yaml."when@dev:\n    probe_import:\n        resource: ../../src/ShowProbeController.php\n        type: attribute\n"];
        yield 'an import that leaves the class out' => ["\$routes->import(__DIR__.'/*.php', 'attribute', false, __DIR__.'/ShowProbeController.php');", 'config/routes/probe.yaml', $yaml];
        yield 'a PSR-4 import that leaves the class out' => ["\$routes->import(['path' => __DIR__.'/', 'namespace' => 'Intakt\\Core\\Probe\\UseCase\\ShowProbe'], 'attribute', false, __DIR__.'/ShowProbeController.php');", 'config/routes/probe.yaml', $yaml];
    }

    public function testAConfigRouteThatCopiesAnAttributeOfAClassTheImportOfItsFileDoesNotLoadFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        file_put_contents($controller, "\nfinal class Second\n{\n    #[Route('/second', name: 'probe_second')]\n    public function __invoke(): void\n    {\n    }\n}\n", FILE_APPEND);
        $second = str_replace('ShowProbeController', 'Second', self::CONTROLLER);
        $sandbox->write('config/routes/probe.yaml', "probe_second:\n    path: /second\n    controller: ".$second."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings);
        self::assertStringStartsWith('Route "probe_second" of '.$second.' could not be verified as an attribute route', $result->findings[0]);
    }

    #[DataProvider('importsOfTheControllersAttributes')]
    public function testEveryFormOfAttributeImportPassesTheGate(string $import, string $routes): void
    {
        $sandbox = $this->attributeSandbox();
        symlink('src', $sandbox->root.'/linked');
        $this->importControllerWith($sandbox, $import);
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '->public();', '->autoconfigure()->public();');
        $sandbox->write('config/routes/probe.yaml', $routes);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([], $result->findings);
        self::assertSame('/probe', $this->listedPathIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function importsOfTheControllersAttributes(): iterable
    {
        yield 'the tagged controller services' => ["\$routes->import('routing.controllers');", ''];
        yield 'a class' => ["\$routes->import('".self::CONTROLLER."', 'attribute');", ''];
        yield 'a folder' => ["\$routes->import(__DIR__.'/', 'attribute');", ''];
        yield 'a symlinked folder' => ["\$routes->import(__DIR__.'/../linked/', 'attribute');", ''];
        yield 'a PSR-4 folder' => ["\$routes->import(['path' => __DIR__.'/', 'namespace' => 'Intakt\\Core\\Probe\\UseCase\\ShowProbe'], 'attribute');", ''];
        yield 'a file in config/routes' => ['', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n"];
        yield 'a file for this environment' => ['', "when@prod:\n    probe_import:\n        resource: ../../src/ShowProbeController.php\n        type: attribute\n"];
    }

    #[DataProvider('declarationsOfARouteFile')]
    public function testAPhpRouteFileThatDeclaresAFunctionOrClassPassesTheGate(string $file, string $import, string $declaration): void
    {
        $sandbox = $this->attributeSandbox();
        $path = str_starts_with($declaration, 'function') ? 'registration_fixture_redirect_path()' : 'RegistrationFixtureRedirect::PATH';
        $sandbox->write($file, <<<PHP
        <?php

        use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

        {$declaration}

        return static function (RoutingConfigurator \$routes): void {
            \$routes->add('fixture_redirect', {$path})
                ->controller('Symfony\Bundle\FrameworkBundle\Controller\RedirectController::urlRedirectAction')
                ->defaults(['path' => '/probe']);
        };
        PHP);
        $sandbox->write('config/routes/when.yaml', $import);

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function declarationsOfARouteFile(): iterable
    {
        $function = "function registration_fixture_redirect_path(): string\n{\n    return '/old';\n}";
        $class = "final class RegistrationFixtureRedirect\n{\n    public const string PATH = '/old';\n}";
        $import = "when@prod:\n    probe_import:\n        resource: ../extra/helper.php\n";

        yield 'a function' => ['config/routes/helper.php', '', $function];
        yield 'a class' => ['config/routes/helper.php', '', $class];
        yield 'a function in a file for this environment' => ['config/extra/helper.php', $import, $function];
        yield 'a class in a file for this environment' => ['config/extra/helper.php', $import, $class];
    }

    public function testAFactoryOfAServiceDeclaredWithAnAbstractApplicationClassIsJudgedByTheObjectItReturns(): void
    {
        $sandbox = $this->abstractEndpointSandbox();
        $this->addService($sandbox, "set('probe.vendor', '".self::ENDPOINT."')->factory([self::class, 'makeController'])", 'return new \Symfony\Bundle\FrameworkBundle\Controller\RedirectController();');
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', "\$container->services()->set('probe.own', '".self::ENDPOINT."')->factory([self::class, 'makeOwn'])->public();\n        \$container->services()->set(");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureRoutes', "public static function makeOwn(): object\n    {\n        return new \\".self::CONTROLLER."();\n    }\n\n    protected function configureRoutes");
        $sandbox->write('config/routes/probe.yaml', "fixture_redirect:\n    path: /old\n    controller: 'probe.vendor::urlRedirectAction'\n    defaults:\n        path: /probe\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);

        $sandbox->write('config/routes/own.yaml', "fixture_own:\n    path: /own\n    controller: probe.own\n");
        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('Route "fixture_own" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[0]);
    }

    #[DataProvider('spellingsOfAnAbstractController')]
    public function testAConfigRouteNamingAnAbstractApplicationClassFailsTheGateWithAFindingThatNamesTheRoute(string $controller): void
    {
        $sandbox = $this->abstractEndpointSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', "\$container->services()->set('probe.abstract', '".self::ENDPOINT."')->public();\n        \$container->services()->set(");
        $sandbox->write('config/routes/probe.yaml', "probe_abstract:\n    path: /abstract\n    controller: '".$controller."'\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings);
        self::assertStringStartsWith('Route "probe_abstract" of '.self::ENDPOINT.' could not be verified as an attribute route', $result->findings[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsOfAnAbstractController(): iterable
    {
        yield 'the class' => [self::ENDPOINT];
        yield 'a method with the attribute the route copies' => [self::ENDPOINT.'::show'];
        yield 'a service without a factory' => ['probe.abstract::show'];
    }

    public function testAConfigRouteNamingItsControllerByServiceIdFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_service:\n    path: /from-service\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_service" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingItsControllerByABackslashedServiceIdFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_backslash:\n    path: /from-backslash\n    controller: '\\probe.show::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_backslash" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAServiceWhoseFactoryBuildsAnApplicationControllerFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $source = str_replace('final class Kernel', "interface Endpoint\n{\n}\n\nfinal class Kernel", (string) file_get_contents($kernel));
        $source = str_replace('$container->services()->set(', "\$container->services()->set('probe.factory', Endpoint::class)->factory([self::class, 'makeController'])->public();\n        \$container->services()->set(", $source);
        $factory = "public static function makeController(): Endpoint\n    {\n        return new \\".self::CONTROLLER."();\n    }\n\n    protected function configureRoutes";
        $sandbox->write('src/Kernel.php', str_replace('protected function configureRoutes', $factory, $source));
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        $sandbox->write('src/ShowProbeController.php', str_replace('final class ShowProbeController', 'final class ShowProbeController implements \Fixture\Endpoint', (string) file_get_contents($controller)));
        $sandbox->write('config/routes/probe.yaml', "probe_factory:\n    path: /edge\n    controller: probe.factory\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_factory" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    // Because the finding also meets an attribute route whose factory returns a class no import loaded, it must not claim that config registers it.
    public function testAnAttributeRouteServedByAFactoryThatReturnsASubclassIsRefusedWithoutBlamingConfig(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show', '".self::CONTROLLER."')->public()", "'".self::CONTROLLER."')->factory([self::class, 'makeDerived'])->public()");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureRoutes', "public static function makeDerived(): object\n    {\n        return new \\Intakt\\Core\\Probe\\UseCase\\ShowProbe\\DerivedController();\n    }\n\n    protected function configureRoutes");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', 'final class ShowProbeController', 'class ShowProbeController');
        file_put_contents($sandbox->root.'/src/ShowProbeController.php', "\nfinal class DerivedController extends ShowProbeController\n{\n}\n", FILE_APPEND);

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('Route "probe_show_probe" of Intakt\Core\Probe\UseCase\ShowProbe\DerivedController could not be verified as an attribute route', $findings[0]);
        self::assertStringContainsString('if a factory returns this class, register the class itself', $findings[0]);
        self::assertStringNotContainsString('is registered in config', implode("\n", $findings));
    }

    public function testAConfigRouteNamingAServiceDeclaredWithAnApplicationClassWhoseFactoryBuildsAVendorControllerPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.outbound', '".self::CONTROLLER."')->factory([self::class, 'makeController'])", 'return new VendorController();');
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "final class VendorController\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('vendor');\n    }\n}\n\nfinal class Kernel");
        $sandbox->write('config/routes/probe.yaml', "probe_outbound:\n    path: /outbound\n    controller: probe.outbound\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    #[DataProvider('objectsWithoutAClassName')]
    public function testAConfigRouteServedByAnObjectThatNamesNoClassFailsTheGate(string $class, string $factoryBody): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.unnamed', ".$class.")->factory([self::class, 'makeController'])", $factoryBody);
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: probe.unnamed\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function objectsWithoutAClassName(): iterable
    {
        yield 'a closure of another application method' => ['\Closure::class', 'return new \\'.self::CONTROLLER.'()->raw(...);'];
        yield 'a closure of the method the attribute is on' => ['\Closure::class', 'return new \\'.self::CONTROLLER.'()->__invoke(...);'];
        yield 'a closure of no application class' => ['\Closure::class', 'return strlen(...);'];
        yield 'an anonymous class' => ['\stdClass::class', 'return new class { public function __invoke(): void {} };'];
    }

    #[DataProvider('controllersThatNameNoClassAndMethod')]
    public function testARouteWhoseControllerNamesNoClassAndMethodFailsTheGate(string $controller): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nuse ".self::CONTROLLER.";\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_unnamed', '/unnamed')->defaults(['_controller' => ".$controller."]);\n};\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_unnamed" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method, so its #[Route] attributes cannot be read: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function controllersThatNameNoClassAndMethod(): iterable
    {
        yield 'an application method as a first-class callable' => ['new ShowProbeController()->raw(...)'];
        yield 'a closure' => ['static function (): void {}'];
        yield 'an invokable object' => ['new ShowProbeController()'];
        yield 'an invokable object with public properties' => ["new class { public string \$a = 'a'; public string \$b = 'b'; public function __invoke(): void {} }"];
        yield 'an array of an object and a method' => ["[new ShowProbeController(), 'raw']"];
        yield 'an array of a class and a closure' => ['[ShowProbeController::class, strlen(...)]'];
        yield 'an array of one string' => ['[ShowProbeController::class]'];
        yield 'an array of three strings' => ["[ShowProbeController::class, 'raw', 'x']"];
        yield 'an array with names for keys' => ["['class' => ShowProbeController::class, 'method' => 'raw']"];
        yield 'an empty array' => ['[]'];
        yield 'a nested array' => ["[[ShowProbeController::class, 'raw']]"];
        yield 'null' => ['null'];
        yield 'an integer' => ['7'];
        yield 'a float' => ['0.5'];
        yield 'a boolean' => ['false'];
        yield 'an object that serializes to the name of a function' => ["new class implements \JsonSerializable, \Stringable { public function jsonSerialize(): string { return in_array('--help', \$_SERVER['argv'], true) ? throw new \LogicException() : 'strlen'; } public function __toString(): string { throw new \LogicException(); } public function __invoke(): void { throw new \LogicException(); } }"];
        yield 'an object that serializes to a list of two strings' => ["new class implements \JsonSerializable { public function jsonSerialize(): array { return ['Vendor\\\\Endpoint', 'raw']; } public function __invoke(): void {} }"];
        yield 'an object with two strings under 0 and 1' => ["(object) ['Vendor\\\\Endpoint', 'raw']"];
        yield 'an enum case, listed as a class and a method' => ['\RoundingMode::HalfEven'];
        yield 'an array of an enum case and a method' => ["[\RoundingMode::HalfEven, 'raw']"];
    }

    public function testANumericRouteServedByAnObjectThatSerializesToAServiceIdIsRefusedWithoutBuildingTheService(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.throwing', \\stdClass::class)->factory([self::class, 'makeController'])", 'throw new \\LogicException();');
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('123', '/numeric')->defaults(['_controller' => new class implements \\JsonSerializable { public function jsonSerialize(): string { return 'probe.throwing'; } public function __invoke(): void {} }]);\n};\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings, implode("\n", $result->findings));
        self::assertStringStartsWith('Route "123" is served by', $result->findings[0]);
    }

    #[DataProvider('routesThatAreNoUtf8')]
    public function testARouteThatIsNoUtf8FailsTheGate(string $name, string $controller): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add(".$name.", '/bytes')->defaults(['_controller' => ".$controller."]);\n};\n");

        self::assertStringContainsString('debug:router printed no route list in JSON', $sandbox->check('--only=registration')->findingsOf('registration'));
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
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_none:\n    path: /none\n");

        self::assertTrue($sandbox->check('--only=registration')->passed('registration'));
    }

    public function testAConfigRouteNamingAClassTheContainerHoldsAsAPrivateServiceOfAnotherClassFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $service = "\$container->services()->set('".self::CONTROLLER."', \\stdClass::class)->private();\n        \$container->services()->alias('one', '".self::CONTROLLER."')->public();\n        \$container->services()->alias('two', '".self::CONTROLLER."')->public();\n        ";
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->extension', $service.'$container->extension');
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /config-only\n    controller: ".self::CONTROLLER."\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    #[DataProvider('servicesSetAtRunTime')]
    public function testAConfigRouteServedByAnObjectTheBootingKernelSetsFailsTheGate(string $mark): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->extension', "\$container->services()->set('probe.set', '".self::CONTROLLER."')".$mark."->public();\n        \$container->extension");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureContainer', "public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->set('probe.set', new \\".self::CONTROLLER."()->raw(...));\n    }\n\n    protected function configureContainer");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: probe.set\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function servicesSetAtRunTime(): iterable
    {
        yield 'a synthetic service' => ['->synthetic()'];
        yield 'a service replaced before it is first used' => [''];
    }

    #[DataProvider('namesTheKernelSetsUnlisted')]
    public function testAConfigRouteServedByAnObjectTheBootingKernelSetsUnderAnUnlistedNameFailsTheGate(string $name, string $console, string $finding): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureContainer', "public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->set('".$name."', new \\".self::CONTROLLER."()->raw(...));\n    }\n\n    protected function configureContainer");
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', $console.'$input = new ArgvInput();');
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: '".$name."'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" '.$finding, $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function namesTheKernelSetsUnlisted(): iterable
    {
        yield 'a class name' => [self::CONTROLLER, '', 'is served by a closure, an object of an anonymous class, one set at run time'];
        yield 'a service ID' => ['probe.unlisted', '', 'is served by a closure, an object of an anonymous class, one set at run time'];
        yield 'the name of a function of the console' => ['console_only', "function console_only(): void\n{\n}\n", 'names a controller that is both a function and a service or class'];
    }

    #[DataProvider('idsOfServicesTheListingHides')]
    public function testAConfigRouteNamingAServiceTheListingHidesAndBootLeavesUnbuiltFailsTheGate(string $id): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->extension', "\$container->services()->set('".$id."', '".self::CONTROLLER."')->tag('container.excluded')->public();\n        \$container->extension");
        $sandbox->write('config/routes/probe.yaml', "probe_hidden:\n    path: /hidden\n    controller: '".$id."::raw'\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings, implode("\n", $result->findings));
        self::assertStringStartsWith('Route "probe_hidden" of '.self::CONTROLLER.' could not be verified as an attribute route', $result->findings[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsOfServicesTheListingHides(): iterable
    {
        yield 'a service ID' => ['probe.hidden'];
        yield 'the name of a PHP class' => ['ArrayObject'];
        yield 'the name of a vendor class' => [Response::class];
    }

    public function testAConfigRouteNamingAServiceTheListingHidesThatBuildsAVendorControllerPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", 'return new \\ArrayObject();');
        $sandbox->write('config/routes/probe.yaml', "probe_hidden:\n    path: /hidden\n    controller: probe.hidden::count\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteNamingAServiceTheListingHidesWhoseFactoryThrowsFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", "throw new \\RuntimeException('password=fixture-sensitive-value');");
        $sandbox->write('config/routes/probe.yaml', "probe_hidden:\n    path: /hidden\n    controller: probe.hidden::raw\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('a controller service a route names cannot be built: RuntimeException', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->output());
    }

    #[DataProvider('routesWhosePathHoldsTheController')]
    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGate(string $route): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n".$route);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_path" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    public function testARouteWhosePathHoldsTheControllerVariableIsNamedWhenItsDefaultServiceCannotBeBuilt(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", "throw new \\RuntimeException('unused default');");
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n    path: '/{_controller}/tail'\n    controller: probe.hidden::count\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_path" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routesWhosePathHoldsTheController(): iterable
    {
        yield 'a requirement and no default' => ["    path: /{_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'an inline requirement' => ["    path: '/{_controller<probe\\.show::raw>}'\n"];
        yield 'an important variable' => ["    path: /{!_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'a default of a vendor controller' => ["    path: /{_controller}\n    controller: ArrayObject\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'a default of a function' => ["    path: /x/{_controller}\n    controller: strlen\n"];
        yield 'a host and no default' => ["    path: /h\n    host: '{_controller}'\n    requirements: {_controller: 'probe\\.show'}\n"];
        yield 'a host and a default of a vendor controller' => ["    path: /h\n    host: '{_controller}.localhost'\n    controller: ArrayObject\n"];
    }

    public function testAFactoryThatReplacesTheServiceOfAnotherRouteDoesNotHideIt(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '$container->extension', "\$container->services()->set('probe.vendor', VendorEndpoint::class)->factory([self::class, 'makeVendor'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('service_container')])->public();\n        \$container->extension");
        $this->replaceIn($kernel, 'protected function configureRoutes', "public static function makeVendor(object \$container): VendorEndpoint\n    {\n        \$container->set('probe.show', new VendorEndpoint());\n\n        return new VendorEndpoint();\n    }\n\n    protected function configureRoutes");
        file_put_contents($kernel, "\nfinal class VendorEndpoint\n{\n    public function __invoke(): void\n    {\n    }\n}\n", FILE_APPEND);
        $sandbox->write('config/routes/probe.yaml', "probe_vendor:\n    path: /vendor\n    controller: probe.vendor\nprobe_show_probe:\n    path: /config-only\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    #[DataProvider('failuresThatHoldASecret')]
    public function testWhatAFailingFactorySaysNeverReachesTheOutputOfTheGate(string $factoryBody, string $finding): void
    {
        $sandbox = $this->attributeSandbox();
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

    public function testALazyServiceTheBootingKernelFetchedDoesNotHideTheServiceOfAnotherRoute(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, 'final class Kernel', "interface VendorEndpoint\n{\n    public function __invoke(): void;\n}\n\nfinal class VendorController implements VendorEndpoint\n{\n    public function __invoke(): void\n    {\n    }\n}\n\nfinal class Kernel");
        $this->replaceIn($kernel, '$container->extension', "\$container->services()->set('probe.lazy', VendorEndpoint::class)->lazy()->public()->factory([self::class, 'makeVendor'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('service_container')]);\n        \$container->extension");
        $this->replaceIn($kernel, 'protected function configureRoutes', "public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('probe.lazy');\n    }\n\n    public static function makeVendor(object \$container): VendorEndpoint\n    {\n        \$container->set('probe.show', new VendorController());\n\n        return new VendorController();\n    }\n\n    protected function configureRoutes");
        $sandbox->write('config/routes/probe.yaml', "probe_lazy:\n    path: /lazy\n    controller: probe.lazy\nprobe_show_probe:\n    path: /config-only\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
        self::assertStringNotContainsString('probe_lazy', $run->findingsOf('registration'));
    }

    public function testAnAttributeRouteOfAControllerThatIsAPublicServicePassesTheGateWithoutBuildingIt(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show', '".self::CONTROLLER."'", "'".self::CONTROLLER."'");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', 'final class ShowProbeController'."\n{", "final class ShowProbeController\n{\n    public function __construct()\n    {\n        throw new \\RuntimeException('built');\n    }\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteNamingALazyProxyOfAnApplicationControllerFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->addService($sandbox, "set('probe.lazy', Endpoint::class)->lazy()->factory([self::class, 'makeController'])", 'return new \\'.self::CONTROLLER.'();');
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "interface Endpoint\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response;\n}\n\nfinal class Kernel");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', 'final class ShowProbeController', 'final class ShowProbeController implements \\Fixture\\Endpoint');
        $sandbox->write('config/routes/probe.yaml', "probe_lazy:\n    path: /lazy\n    controller: probe.lazy\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_lazy" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAnArrayControllerWhoseServiceIdHoldsADoubleColonFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show'", "'fixture::endpoint'");
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_array', '/array')->controller(['fixture::endpoint', 'raw']);\n    \$routes->add('probe_reversed', '/reversed')->controller([1 => 'raw', 0 => 'fixture::endpoint']);\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_array" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
        self::assertStringContainsString('Route "probe_reversed" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAServiceWhoseFactoryThrowsFailsTheGateWithTheClassOfItsError(): void
    {
        $sandbox = $this->attributeSandbox();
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

    public function testAConfigRouteNamingAFunctionThatSharesAnApplicationServiceIdFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $sandbox->write('src/Kernel.php', str_replace("'probe.show'", "'fixture_vendor_endpoint'", (string) file_get_contents($kernel)));
        $console = $sandbox->root.'/bin/console';
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', "function fixture_vendor_endpoint(): string\n{\n    return 'vendor';\n}\n\$input = new ArgvInput();", (string) file_get_contents($console)));
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: fixture_vendor_endpoint\n");

        $run = $sandbox->check('--only=registration');

        self::assertStringContainsString("'fixture_vendor_endpoint'", (string) file_get_contents($kernel));
        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "vendor_function" names a controller that is both a function and a service or class', $run->findingsOf('registration'));
    }

    public function testTheFindingOfAControllerThatIsBothAFunctionAndAServiceRepeatsNoResolvedParameter(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show'", "'fixture_resolved_endpoint'");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', "\$container->parameters()->set('env(PROBE_ENDPOINT)', 'fixture_resolved_endpoint');\n        \$container->parameters()->set('probe_endpoint', '%env(PROBE_ENDPOINT)%');\n        \$container->services()->set(");
        $sandbox->write('src/functions.php', "<?php\n\nfunction fixture_resolved_endpoint(): void\n{\n}\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "require_once __DIR__.'/ShowProbeController.php';", "require_once __DIR__.'/ShowProbeController.php';\nrequire_once __DIR__.'/functions.php';");
        $sandbox->write('config/routes/probe.yaml', "probe_ambiguous:\n    path: /ambiguous\n    controller: '%probe_endpoint%'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_ambiguous" names a controller that is both a function and a service or class', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture_resolved_endpoint', $run->output());
    }

    public function testAConfigRouteNamingAFunctionThatSharesTheIdOfAServiceWithAThrowingFactoryIsRefusedWithoutBuildingIt(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $source = str_replace('$container->services()->set(', "\$container->services()->set('Fixture\\\\endpoint', \\stdClass::class)->factory([self::class, 'unusedFactory'])->public();\n        \$container->services()->set(", (string) file_get_contents($kernel));
        $factory = "public static function unusedFactory(): never\n    {\n        throw new \\RuntimeException('unused factory was called');\n    }\n\n    protected function configureRoutes";
        $sandbox->write('src/Kernel.php', str_replace('protected function configureRoutes', $factory, $source)."\nfunction endpoint(): string\n{\n    return 'served';\n}\n");
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: 'Fixture\\endpoint'\n");

        $run = $sandbox->check('--only=registration');

        self::assertStringContainsString('unusedFactory', (string) file_get_contents($kernel));
        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "vendor_function" names a controller that is both a function and a service or class', $run->findingsOf('registration'));
    }

    /**
     * @param list<string> $findings
     */
    #[DataProvider('routesNamingALazyService')]
    public function testALazyServiceTheBootingKernelFetchedIsInitializedOnlyForARouteThatNamesNoFunction(string $name, string $routes, array $findings): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->addService($sandbox, 'set('.var_export($name, true).", Endpoint::class)->lazy()->factory([self::class, 'makeController'])", "throw new \\RuntimeException('initialized');");
        $this->replaceIn($kernel, 'final class Kernel', "interface Endpoint\n{\n    public function __invoke(): void;\n}\n\nfinal class Kernel");
        $this->replaceIn($kernel, 'protected function configureContainer', "public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get(".var_export($name, true).");\n    }\n\n    protected function configureContainer");
        file_put_contents($kernel, "\nfunction endpoint(): void\n{\n}\n", FILE_APPEND);
        $sandbox->write('config/routes/probe.yaml', $routes."probe_show_probe:\n    path: /config-only\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());

        foreach ($findings as $finding) {
            self::assertStringContainsString($finding, $run->findingsOf('registration'));
        }

        self::assertSame([] === $findings, str_contains($run->findingsOf('registration'), 'cannot be built'));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function routesNamingALazyService(): iterable
    {
        $judged = 'Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route';
        $function = "probe_function:\n    path: /function\n    controller: 'Fixture\\endpoint'\n";
        $ambiguous = 'Route "probe_function" names a controller that is both a function and a service or class';

        yield 'a route that names a function' => ['Fixture\endpoint', $function, [$ambiguous, $judged]];
        yield 'a route that names a function with a leading backslash' => ['Fixture\endpoint', str_replace("'Fix", "'\\Fix", $function), [$ambiguous, $judged]];
        // Because the second route is served by the service, whatever the function is, a factory that throws fails closed for it.
        yield 'a method of the service beside the function' => ['Fixture\endpoint', $function."probe_method:\n    path: /method\n    controller: 'Fixture\\endpoint::__invoke'\n", []];
        yield 'a route that names no function' => ['probe.lazy', "probe_lazy:\n    path: /lazy\n    controller: probe.lazy\n", []];
    }

    #[DataProvider('functionsThatShareAName')]
    public function testAConfigRouteNamingAFunctionOnlyTheConsoleDeclaresFailsTheGateWhereItSharesAName(string $function, string $controller): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show'", "'console_only'");
        file_put_contents($sandbox->root.'/src/console_only.php', "<?php\n".$function);
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "require dirname(__DIR__).'/src/console_only.php';\n\$input = new ArgvInput();");
        $sandbox->write('config/routes/probe.yaml', "probe_web:\n    path: /web\n    controller: '".$controller."'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_web" names a controller that is both a function and a service or class', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function functionsThatShareAName(): iterable
    {
        yield 'with a service' => ['function console_only(): void {}', 'console_only'];
        yield 'with a service, spelled with a backslash' => ['function console_only(): void {}', '\console_only'];
        yield 'with a class' => ['namespace '.substr(self::CONTROLLER, 0, (int) strrpos(self::CONTROLLER, '\\')).'; function ShowProbeController(): void {}', self::CONTROLLER];
    }

    public function testAConfigRouteNamingAFunctionThatSharesNoNamePassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: phpversion\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteOfAVendorControllerPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "vendor_redirect:\n    path: /old\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController\n    defaults:\n        path: /probe\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    #[DataProvider('attributesThatDeclareSeveralPaths')]
    public function testAnAttributeRouteWhosePathIsPrefixedOrLocalizedPassesTheGate(string $search, string $replacement, string $route): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', $search, $replacement);

        self::assertStringContainsString($route, $sandbox->run(PHP_BINARY, 'bin/console', 'debug:router', '--env=prod', '--raw')->output);
        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function attributesThatDeclareSeveralPaths(): iterable
    {
        yield 'a class-level prefix' => ['final class ShowProbeController', "#[Route('/prefix', name: 'prefix_')]\nfinal class ShowProbeController", '/prefix/probe/raw'];
        yield 'localized paths' => ["#[Route('/probe', ", "#[Route(['en' => '/probe', 'de' => '/sonde'], ", '/sonde'];
        yield 'a localized class-level prefix' => ['final class ShowProbeController', "#[Route(['en' => '/en', 'de' => '/de'])]\nfinal class ShowProbeController", '/de/probe/raw'];
    }

    public function testAnAttributeRouteWithANumericNamePassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        $sandbox->write('src/ShowProbeController.php', str_replace("#[Route('/probe', name: 'probe_show_probe')]", "#[Route('/board', name: '123')]", (string) file_get_contents($controller)));

        $run = $sandbox->check('--only=registration');

        self::assertStringContainsString("name: '123'", (string) file_get_contents($controller));
        self::assertTrue($run->passed('registration'), $run->output());
    }

    #[DataProvider('attributePathsTheRouterResolves')]
    public function testAnImportedAttributeRouteWhosePathTheRouterResolvesPassesTheGate(string $path, string $listed): void
    {
        $sandbox = $this->sandboxWithAttributePath($path);

        $run = $sandbox->check('--only=registration');

        self::assertSame($listed, $this->listedPathIn($sandbox));
        self::assertTrue($run->passed('registration'), $run->output());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function attributePathsTheRouterResolves(): iterable
    {
        yield 'a parameter' => ['%probe_path%', '/configured'];
        yield 'a parameter inside a path' => ['/{id}/%probe_number%/x', '/{id}/7/x'];
        yield 'a parameter whose value is an inline requirement' => ['/%probe_inline%', '/{id}'];
        yield 'a parameter from an environment variable' => ['/%probe_env%', '/'.self::MARKER];
        yield 'an escaped percent sign' => ['/50%%', '/50%'];
        yield 'an escaped parameter' => ['/%%probe_path%%', '/%probe_path%'];
        yield 'a lone percent sign' => ['/50%', '/50%'];
    }

    #[DataProvider('rawAttributePaths')]
    public function testAConfigRouteWhosePathIsTheRawTextOfAnAttributeFailsTheGate(string $path, string $escaped): void
    {
        $sandbox = $this->sandboxWithAttributePath($path);
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: '".$escaped."'\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings);
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $result->findings[0]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rawAttributePaths(): iterable
    {
        yield 'a parameter' => ['/%probe_path%', '/%%probe_path%%'];
        yield 'a parameter that does not exist' => ['/%probe_gone%', '/%%probe_gone%%'];
        yield 'a parameter that is no string' => ['/%probe_list%', '/%%probe_list%%'];
        yield 'an environment placeholder' => ['/%env(PROBE_SECRET)%', '/%%env(PROBE_SECRET)%%'];
    }

    public function testAFindingRepeatsNoResolvedParameter(): void
    {
        $sandbox = $this->sandboxWithAttributePath('/probe');
        $controller = self::CONTROLLER;
        $sandbox->write('config/routes/probe.yaml', <<<YAML
        probe_path:
            path: '/%probe_env%'
            controller: {$controller}
        probe_method:
            path: /method
            controller: '{$controller}::%probe_env%'
        probe_gone:
            path: /gone
            controller: 'Intakt\\%probe_env%'
        probe_closure:
            path: '/closure/%probe_env%'
            controller: probe.synthetic
        probe_function:
            path: '/function/%probe_env%'
            controller: fixture_endpoint
        YAML);
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', "\$container->services()->set('probe.synthetic', \\Closure::class)->synthetic()->public();\n        \$container->services()->set('fixture_endpoint', \\stdClass::class)->public();\n        \$container->services()->set(");
        $sandbox->write('src/functions.php', "<?php\nfunction fixture_endpoint(): void\n{\n}\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "require_once __DIR__.'/ShowProbeController.php';", "require_once __DIR__.'/ShowProbeController.php';\nrequire_once __DIR__.'/functions.php';");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(5, $result->findings, implode("\n", $result->findings));
        self::assertStringNotContainsString(self::MARKER, implode("\n", $result->findings));
    }

    public function testAConfigRouteOfAClassTheConsoleCannotLoadFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_gone:\n    path: /gone\n    controller: Intakt\\Core\\Probe\\UseCase\\Gone\\GoneController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_gone" is served by a controller class the booted console cannot load', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAnApplicationControllerByAClassAliasOutsideTheNamespaceFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        $sandbox->write('src/ShowProbeController.php', file_get_contents($controller)."\nclass_alias(ShowProbeController::class, 'Fixture\\ControllerAlias');\n");
        $sandbox->write('config/routes/probe.yaml', "probe_config_alias:\n    path: /from-alias\n    controller: 'Fixture\\ControllerAlias::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_config_alias" of Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAnAliasThatLoadingALaterRoutesClassDeclaresFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('src/LateController.php', "<?php\nnamespace Fixture;\nfinal class LateController\n{\n    public function __invoke(): void\n    {\n    }\n}\nclass_alias('".self::CONTROLLER."', 'Fixture\\\\LateAlias');\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "spl_autoload_register(static function (string \$class): void {\n    if ('Fixture\\\\LateController' === \$class) {\n        require __DIR__.'/LateController.php';\n    }\n});\n\nfinal class Kernel");
        $sandbox->write('config/routes/probe.yaml', "probe_alias:\n    path: /alias\n    controller: 'Fixture\\LateAlias::raw'\nprobe_late:\n    path: /late\n    controller: Fixture\\LateController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_alias" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConsoleWhoseAttributeReadingBootFailsFailsTheGateWithoutRepeatingItsErrorOutput(): void
    {
        $sandbox = $this->attributeSandbox();
        $console = $sandbox->root.'/bin/console';
        $failWhenHooked = "if ('' !== ini_get('auto_prepend_file')) {\n    fwrite(STDERR, \"attribute boot failed: fixture error\\n\");\n    exit(1);\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failWhenHooked, (string) file_get_contents($console)));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: debug:router exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture error', $run->findingsOf('registration'));
    }

    public function testAConsoleThatDoesNotBootFailsTheGateByItsExitCodeAlone(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('src/Kernel.php', "<?php\nfwrite(STDERR, \"kernel broke: no bundle\\n\");\nexit(1);\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('kernel broke', $run->findingsOf('registration'));
    }

    public function testAConsoleThatPrintsNoJsonFailsTheGateWithoutItsErrorLine(): void
    {
        $sandbox = $this->attributeSandbox();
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
        $sandbox = $this->attributeSandbox();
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
        $sandbox = $this->attributeSandbox();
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
        $sandbox = $this->attributeSandbox();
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

    public function testAnApplicationCommandTaggedInConfigWithoutTheAttributeFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox("final class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n    protected function configure(): void\n    {\n        \$this->setName('probe:run');\n    }\n}", "->tag('console.command', ['command' => 'probe:run'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service console.command, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.'], $result->findings);
    }

    public function testAnApplicationCommandWhoseConfigTagNamesAnotherCommandFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), "->tag('console.command', ['command' => 'probe:other'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand is tagged console.command with the command "probe:other", which its #[AsCommand] does not declare as its name or an alias. If config sets that name, remove it there and change #[AsCommand(name: ...)] or its aliases instead.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function numericCommandTags(): iterable
    {
        yield 'an integer' => ['123', 'int'];
        yield 'a float' => ['1.5', 'float'];
        yield 'the integer zero' => ['0', 'int'];
        yield 'a whole float the listing prints as an integer' => ['100000000000000.0', 'int'];
    }

    #[DataProvider('numericCommandTags')]
    public function testAnApplicationCommandWhoseConfigTagNamesANumberFailsTheGateEvenWhenItsAttributeDeclaresThatAlias(string $number, string $type): void
    {
        $sandbox = $this->commandSandbox("#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['".$number."'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => ".$number.'])');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service "probe.command" of Intakt\Core\Probe\ProbeCommand is tagged console.command with a command name that is not a string ('.$type.'). Declare the name in #[AsCommand(name: ...)] or its aliases, and remove it from config or write it there as a string that matches.'], $result->findings);
    }

    public function testAnApplicationCommandWhoseConfigTagNamesItsAliasAsAStringPassesTheGate(): void
    {
        $sandbox = $this->commandSandbox("#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['123'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => '123'])");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([], $result->findings);
    }

    public function testApplicationCommandsRegisteredWithTheAttributePassTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), '->autoconfigure()');

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testACommandTaggedInConfigWithAnAliasOfItsAttributePassesTheGate(): void
    {
        $sandbox = $this->commandSandbox($this->attributeCommand(), "->tag('console.command', ['command' => 'probe'])");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAVendorCommandTaggedInConfigIsNoFinding(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set('vendor.command', \\Symfony\\Component\\Console\\Command\\HelpCommand::class)->tag('console.command', ['command' => 'vendor:help']);\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAVendorCommandTaggedInConfigWithACommandThatIsNoStringIsNoFinding(): void
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set('vendor.command', \\Symfony\\Component\\Console\\Command\\HelpCommand::class)->tag('console.command', ['command' => true]);\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertTrue($result->isPassing(), $result->toJson());
    }

    public function testAHiddenApplicationCommandTaggedInConfigWithoutTheAttributeFailsTheGate(): void
    {
        $sandbox = $this->commandSandbox("final class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}", "->tag('console.command', ['command' => 'probe:run'])", '.probe.command');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Command service ".probe.command" of Intakt\Core\Probe\ProbeCommand could not be verified as an attribute command: it carries no #[AsCommand]. If config tags this service console.command, remove that registration and declare #[AsCommand(name: \'<name>\')] on the class; Symfony then tags it itself.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCommandListings(): iterable
    {
        yield 'no definitions' => ['{"definitions":null}'];
        yield 'a definition without a class' => ['{"definitions":{"probe.command":{"tags":[]}}}'];
        yield 'a definition without tags' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand"}}}'];
        yield 'a command tag holding a list' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand","tags":[{"name":"console.command","parameters":{"command":["probe:run"]}}]}}}'];
        yield 'a command tag holding a bool' => ['{"definitions":{"probe.command":{"class":"Intakt\\\\Core\\\\Probe\\\\ProbeCommand","tags":[{"name":"console.command","parameters":{"command":true}}]}}}'];
    }

    #[DataProvider('malformedCommandListings')]
    public function testACommandListingWithoutReadableDefinitionsFailsTheGate(string $listing): void
    {
        $sandbox = $this->attributeSandbox();
        $console = (string) file_get_contents($sandbox->root.'/bin/console');
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', "if (in_array('--tag=console.command', \$argv, true)) {\n    echo ".var_export($listing, true).";\n    exit(0);\n}\n\$input = new ArgvInput();", $console));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container printed no command definitions with a class and tags each, so the commands cannot be read', $run->findingsOf('registration'));
    }

    public function testACommandListingThatThrowsFailsTheGateWithItsExitCodeAlone(): void
    {
        $sandbox = $this->attributeSandbox();
        $console = (string) file_get_contents($sandbox->root.'/bin/console');
        $sandbox->write('src/ListingFailure.php', "<?php return new \\RuntimeException('configuration value: fixture-sensitive-value');\n");
        $failure = "if (in_array('--tag=console.command', \$argv, true)) {\n    new \\Symfony\\Component\\Console\\Application()->renderThrowable(require dirname(__DIR__).'/src/ListingFailure.php', new \\Symfony\\Component\\Console\\Output\\ConsoleOutput()->getErrorOutput());\n    exit(1);\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failure, $console));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:container exited with 1', $run->findingsOf('registration'));
        self::assertStringNotContainsString('ListingFailure.php', $run->findingsOf('registration'));
        self::assertStringNotContainsString('fixture-sensitive-value', $run->findingsOf('registration'));
    }

    private function attributeCommand(): string
    {
        return "#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(name: 'probe:run', aliases: ['probe'])]\nfinal class ProbeCommand extends \\Symfony\\Component\\Console\\Command\\Command\n{\n}";
    }

    private function commandSandbox(string $class, string $registration, string $id = 'probe.command'): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        file_put_contents($sandbox->root.'/src/ProbeCommand.php', "<?php\n\nnamespace Intakt\\Core\\Probe;\n\n".$class."\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "require_once __DIR__.'/ProbeCommand.php';\n\nfinal class Kernel");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "->public();\n", "->public();\n        \$container->services()->set(".var_export($id, true).", 'Intakt\\Core\\Probe\\ProbeCommand')".$registration.";\n");

        return $sandbox;
    }

    private function attributeSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('registration-attribute');
        $sandbox->useInstalledSymfony();

        return $sandbox;
    }

    // Because a route the kernel's boot loads only on its first load is gone on any later one, the kernel imports the folder config/first-load only until its own boot has loaded the routes.
    private function sandboxLoadingRoutesInBoot(string $file, string $firstLoadRoutes): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->loadRoutesInBoot($sandbox);
        $this->replaceIn($kernel, "'glob');\n", "'glob');\n        if (!\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/../config/first-load/*.{php,yaml}', 'glob');\n        }\n");
        $sandbox->write('config/first-load/'.$file, $firstLoadRoutes);

        return $sandbox;
    }

    private function loadRoutesInBoot(Sandbox $sandbox): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '    protected function configureContainer', "    private bool \$routesLoaded = false;\n\n    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n        \$this->routesLoaded = true;\n    }\n\n    protected function configureContainer");
    }

    private function abstractEndpointSandbox(): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        file_put_contents($sandbox->root.'/src/ShowProbeController.php', "\nabstract class Endpoint\n{\n    #[Route('/abstract', name: 'probe_abstract')]\n    public static function show(): void\n    {\n    }\n}\n", FILE_APPEND);

        return $sandbox;
    }

    private function importControllerWith(Sandbox $sandbox, string $import): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');", $import);
    }

    private function importThroughOwnLoader(Sandbox $sandbox, string $beforeReturn): void
    {
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = new \\Symfony\\Component\\Routing\\Loader\\AttributeRouteControllerLoader()->load('".self::CONTROLLER."');\n        ".$beforeReturn.'return $routes;');
    }

    private function addOwnLoader(string $kernel, string $body): void
    {
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.own_loader', OwnLoader::class)->tag('routing.loader');");
        $this->replaceIn($kernel, 'final class Kernel', "final class OwnLoader extends \\Symfony\\Component\\Config\\Loader\\Loader\n{\n    public function load(mixed \$resource, ?string \$type = null): mixed\n    {\n        ".$body."\n    }\n\n    public function supports(mixed \$resource, ?string \$type = null): bool\n    {\n        return 'own' === \$type;\n    }\n}\n\nfinal class Kernel");
    }

    private function sandboxWithAttributePath(string $path): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        $parameters = ['probe_path' => '/configured', 'probe_number' => 7, 'probe_inline' => '{id<\d+>}', 'probe_list' => ['/probe'], 'env(PROBE_SECRET)' => self::MARKER, 'probe_env' => '%env(PROBE_SECRET)%'];
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', 'array_map($container->parameters()->set(...), array_keys('.var_export($parameters, true).'), '.var_export($parameters, true).");\n        \$container->services()->set(");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "'/probe',", var_export($path, true).',');

        return $sandbox;
    }

    private function addService(Sandbox $sandbox, string $definition, string $factoryBody): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', '$container->services()->'.$definition."->public();\n        \$container->services()->set(");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureRoutes', "public static function makeController(): object\n    {\n        ".$factoryBody."\n    }\n\n    protected function configureRoutes");
    }

    private function replaceIn(string $file, string $search, string $replacement): void
    {
        $source = (string) file_get_contents($file);

        self::assertStringContainsString($search, $source);
        file_put_contents($file, str_replace($search, $replacement, $source));
    }

    private function listedPathIn(Sandbox $sandbox): ?string
    {
        $cache = ScratchDirectory::create('intakt-registration-test');
        self::assertInstanceOf(ScratchDirectory::class, $cache);

        try {
            $routes = new BootedConsole(new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null), $cache)->routes();
        } finally {
            $cache->discard();
        }

        return is_string($routes) ? $routes : $routes->get('probe_show_probe')?->getPath();
    }
}
