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
final class RegistrationGateTest extends RegistrationGateTestCase
{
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
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_service:\n    path: /from-service\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_service" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingItsControllerByABackslashedServiceIdFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_backslash:\n    path: /from-backslash\n    controller: '\\probe.show::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_backslash" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAServiceWhoseFactoryBuildsAnApplicationControllerFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.outbound', '".self::CONTROLLER."')->factory([self::class, 'makeController'])", 'return new VendorController();');
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "final class VendorController\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('vendor');\n    }\n}\n\nfinal class Kernel");
        $sandbox->write('config/routes/probe.yaml', "probe_outbound:\n    path: /outbound\n    controller: probe.outbound\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    #[DataProvider('objectsWithoutAClassName')]
    public function testAConfigRouteServedByAnObjectThatNamesNoClassFailsTheGate(string $class, string $factoryBody): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.throwing', \\stdClass::class)->factory([self::class, 'makeController'])", 'throw new \\LogicException();');
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('123', '/numeric')->defaults(['_controller' => new class implements \\JsonSerializable { public function jsonSerialize(): string { return 'probe.throwing'; } public function __invoke(): void {} }]);\n};\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings, implode("\n", $result->findings));
        self::assertStringStartsWith('Route "123" is served by', $result->findings[0]);
    }

    #[DataProvider('routesThatAreNoUtf8')]
    public function testARouteThatIsNoUtf8FailsTheGate(string $name, string $controller): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_none:\n    path: /none\n");

        self::assertTrue($sandbox->check('--only=registration')->passed('registration'));
    }

    public function testAConfigRouteNamingAClassTheContainerHoldsAsAPrivateServiceOfAnotherClassFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", 'return new \\ArrayObject();');
        $sandbox->write('config/routes/probe.yaml', "probe_hidden:\n    path: /hidden\n    controller: probe.hidden::count\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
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

    #[DataProvider('routesWhosePathHoldsTheController')]
    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGate(string $route): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n".$route);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_path" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    public function testARouteWhosePathHoldsTheControllerVariableIsNamedWhenItsDefaultServiceCannotBeBuilt(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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

    public function testALazyServiceTheBootingKernelFetchedDoesNotHideTheServiceOfAnotherRoute(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show', '".self::CONTROLLER."'", "'".self::CONTROLLER."'");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', 'final class ShowProbeController'."\n{", "final class ShowProbeController\n{\n    public function __construct()\n    {\n        throw new \\RuntimeException('built');\n    }\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteNamingALazyProxyOfAnApplicationControllerFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "'probe.show'", "'fixture::endpoint'");
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_array', '/array')->controller(['fixture::endpoint', 'raw']);\n    \$routes->add('probe_reversed', '/reversed')->controller([1 => 'raw', 0 => 'fixture::endpoint']);\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_array" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
        self::assertStringContainsString('Route "probe_reversed" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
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
        self::assertStringContainsString('the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: debug:router exited with 1', $run->findingsOf('registration'));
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

    // Because a route the kernel's boot loads only on its first load is gone on any later one, the kernel imports the folder config/first-load only until its own boot has loaded the routes.
    private function sandboxLoadingRoutesInBoot(string $file, string $firstLoadRoutes): Sandbox
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        file_put_contents($sandbox->root.'/src/ShowProbeController.php', "\nabstract class Endpoint\n{\n    #[Route('/abstract', name: 'probe_abstract')]\n    public static function show(): void\n    {\n    }\n}\n", FILE_APPEND);

        return $sandbox;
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
}
