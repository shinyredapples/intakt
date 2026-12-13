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
#[UsesClass(CommandsRegisteredByAttribute::class)]
#[UsesClass(CommandDefinitions::class)]
#[UsesClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateServicesTest extends RegistrationGateTestCase
{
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

    private function abstractEndpointSandbox(): Sandbox
    {
        $sandbox = $this->routeSandbox();
        file_put_contents($sandbox->root.'/src/ShowProbeController.php', "\nabstract class Endpoint\n{\n    #[Route('/abstract', name: 'probe_abstract')]\n    public static function show(): void\n    {\n    }\n}\n", FILE_APPEND);

        return $sandbox;
    }
}
