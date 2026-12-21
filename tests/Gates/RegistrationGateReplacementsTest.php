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

#[CoversClass(RegistrationGate::class)]
#[CoversClass(RoutesUseTheirAttributes::class)]
#[CoversClass(RouteLoads::class)]
#[UsesClass(CommandsRegisteredByAttribute::class)]
#[UsesClass(CommandDefinitions::class)]
#[UsesClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateReplacementsTest extends RegistrationGateTestCase
{
    public function testARouteOfAnApplicationClassRegisteredInYamlFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_yaml:\n    path: /from-yaml\n    controller: ".self::CONTROLLER."\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_yaml" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testTheFindingOfAConfigRouteNamesTheRuleAndTheAttributeToDeclare(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_yaml:\n    path: /from-yaml\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_yaml" of '.self::CONTROLLER.' could not be verified as an attribute route: no #[Route] of a class an attribute import loaded declares its name, path and method. If config registers the route, remove it there and declare #[Route(name: \'probe_by_yaml\')] on the controller method; if a factory returns this class, register the class itself as a controller with #[Route].'], $result->findings);
    }

    public function testARouteOfAnApplicationClassRegisteredInPhpConfigFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_by_php', '/from-php')->controller('".self::CONTROLLER."::raw');\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_php" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteWithAnAttributeRoutesNameAndPathButAnotherMethodFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."::raw\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteAtTheBareAttributePathThatReplacesARouteOfAPrefixedImportFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->prefix('/prefixed');");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertContains(self::REPLACEMENT, $result->findings);
    }

    #[DataProvider('replacementsThatChangeOnlyADefault')]
    public function testAConfigRouteThatReplacesAnAttributeRouteChangingOnlyADefaultFailsTheGate(string $file, string $routes): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REPLACEMENT], $result->findings);
    }

    public function testAConfigRouteThatReplacesAnAttributeRouteBehindTheRoutingComponentsRouterFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.router', \\Symfony\\Component\\Routing\\Router::class)->factory([self::class, 'componentRouter'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('routing.loader')]);\n        \$container->services()->alias('router', 'fixture.router')->public();");
        $this->replaceIn($kernel, '    protected function configureContainer', "    public static function componentRouter(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\Router\n    {\n        return new \\Symfony\\Component\\Routing\\Router(new \\Symfony\\Component\\Routing\\Loader\\ClosureLoader(), static fn (): \\Symfony\\Component\\Routing\\RouteCollection => \$loader->load('kernel::loadRoutes', 'service'));\n    }\n\n    protected function configureContainer");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REPLACEMENT], $result->findings);
    }

    // Because Symfony refuses an alias that resolves in a circle, the check by recorded name fails on this config when it looks up the boot's names.
    public function testReloadedAliasesInACircleAtTheNamesOfRoutesOnlyTheBootsFirstLoadRegistersFailTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /replaced\nprobe_show_probe_raw:\n    path: /replaced/raw\n");
        $sandbox->write('config/routes/circle.php', "<?php\n\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n\$routes->addAlias('p_probe_show_probe', 'p_probe_show_probe_raw');\n\$routes->addAlias('p_probe_show_probe_raw', 'p_probe_show_probe');\n\nreturn \$routes;\n");

        self::assertSame([self::UNREADABLE.'debug:router exited with 255'], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    #[DataProvider('firstLoadReplacementsThatChangeAValue')]
    public function testAConfigRouteOnlyTheBootsFirstLoadRegistersThatChangesAValueOfTheAttributeRouteFailsTheGate(string $change): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n".$change);

        self::assertSame([self::REPLACEMENT, sprintf(self::CHANGED, '"probe_show_probe"')], $sandbox->gateResult(new RegistrationGate())->findings);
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

        self::assertCount(2, $findings);
        self::assertStringStartsWith('Route "probe_show_probe" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method', $findings[0]);
        self::assertSame(sprintf(self::CHANGED, '"probe_show_probe"'), $findings[1]);
    }

    public function testAConfigRouteOnlyTheBootsFirstLoadRegistersWithAVendorControllerFailsTheGate(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        self::assertSame([self::REPLACEMENT, sprintf(self::CHANGED, '"probe_show_probe"')], $sandbox->gateResult(new RegistrationGate())->findings);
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

        self::assertSame([self::REPLACEMENT, sprintf(self::CHANGED, '"probe_show_probe"')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAPrefixOnlyTheBootsFirstLoadAppliesCannotHideEqualConfigRoutesThatReplaceItsAttributeRoutes(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', '');
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix(\$this->routesLoaded ? '' : 'p_');");
        $this->addControllerlessPrefixedRoutesAfterTheImports($sandbox);

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe'), $findings);
        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe_raw'), $findings);
    }

    public function testAPrefixedImportOnlyTheBootsFirstLoadAddsBesideTheBareOneCannotHideEqualConfigRoutesThatReplaceItsRoutes(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute')->namePrefix('p_');\n};\n");
        $this->addControllerlessPrefixedRoutesAfterTheImports($sandbox);

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe'), $findings);
        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe_raw'), $findings);
    }

    public function testAClassOnlyTheBootsFirstLoadImportsFailsTheGateAsUnobserved(): void
    {
        $sandbox = $this->sandboxLoadingRoutesInBoot('probe.yaml', "probe:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "        \$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n", '');

        self::assertContains(self::UNOBSERVED, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testRoutesOfAnAttributeImportThatReachesNoWrappedLoaderCountAsConfigured(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importThroughOwnLoader($sandbox, '');

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(3, $result->findings);
        self::assertStringStartsWith('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $result->findings[0]);
        self::assertSame(self::UNOBSERVED, $result->findings[2]);
    }

    public function testAVendorReplacementOfARouteAnAttributeImportPastTheWrappedLoadersLoadedFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importThroughOwnLoader($sandbox, "\$routes->remove('probe_show_probe_raw');\n\n        ");
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::UNOBSERVED], $result->findings);
    }

    public function testControllerlessReplacementsOfEveryRouteAnAttributeImportPastTheWrappedLoadersLoadedFailTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importThroughOwnLoader($sandbox, '');
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\nprobe_show_probe_raw:\n    path: /probe/raw\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::UNOBSERVED], $result->findings);
    }

    public function testAVendorRouteALoaderOutsideSymfonyReturnsUnderAnAttributeRoutesNameFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/probe', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        return \$routes;");

        self::assertSame([self::REPLACEMENT], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteALoaderOutsideSymfonyMergesIntoAnAttributeImportChangingOnlyADefaultFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$configured = \$this->import(__DIR__.'/../config/replacement.yaml', 'yaml');\n        foreach (\$routes->all() as \$name => \$route) {\n            if (null === \$configured->get(\$name)) {\n                \$configured->add(\$name, \$route);\n            }\n        }\n\n        return \$configured;");
        $sandbox->write('config/replacement.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."\n    defaults: {source: config}\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('Route "probe_show_probe" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[0]);
        self::assertStringStartsWith('Route "probe_show_probe_raw" of '.self::CONTROLLER.' could not be verified as an attribute route', $findings[1]);
    }

    #[DataProvider('attributeLoaderSubclassesThatMerge')]
    public function testAConfigRouteAnAttributeLoaderSubclassMergesIntoItsImportChangingOnlyADefaultFailsTheGate(string $service, string $declaration, ?string $loaderFile = null): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->importThroughOwnLoader($sandbox, "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->add('own_redirect', new \\Symfony\\Component\\Routing\\Route('/own', ['_controller' => 'Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction', 'path' => '/elsewhere']));\n\n        ");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because a route the kernel's boot loads only on its first load is gone on any later one, the kernel imports the folder config/first-load only until its own boot has loaded the routes.
    private function sandboxLoadingRoutesInBoot(string $file, string $firstLoadRoutes): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '    protected function configureContainer', "    private bool \$routesLoaded = false;\n\n    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n        \$this->routesLoaded = true;\n    }\n\n    protected function configureContainer");
        $this->replaceIn($kernel, "'glob');\n", "'glob');\n        if (!\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/../config/first-load/*.{php,yaml}', 'glob');\n        }\n");
        $sandbox->write('config/first-load/'.$file, $firstLoadRoutes);

        return $sandbox;
    }

    // Because these routes come after every import on both loads, each replaces the attribute route the boot's first load serves under its name, while the reload serves both apart.
    private function addControllerlessPrefixedRoutesAfterTheImports(Sandbox $sandbox): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "/../config/first-load/*.{php,yaml}', 'glob');\n        }\n", "/../config/first-load/*.{php,yaml}', 'glob');\n        }\n        \$routes->add('p_probe_show_probe', '/replaced');\n        \$routes->add('p_probe_show_probe_raw', '/replaced/raw');\n");
    }

    private function importThroughOwnLoader(Sandbox $sandbox, string $beforeReturn): void
    {
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($kernel, "\$routes = new \\Symfony\\Component\\Routing\\Loader\\AttributeRouteControllerLoader()->load('".self::CONTROLLER."');\n        ".$beforeReturn.'return $routes;');
    }
}
