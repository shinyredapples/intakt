<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\RegistrationGate;
use Intakt\Gates\Routing\RoutesUseTheirAttributes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RegistrationGate::class)]
#[CoversClass(RoutesUseTheirAttributes::class)]
#[UsesClass(BootedConsole::class)]
final class RegistrationGateTest extends SandboxTestCase
{
    private const string CONTROLLER = 'Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController';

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
        self::assertStringContainsString('Route "probe_by_yaml" (path /from-yaml) of '.self::CONTROLLER.'::__invoke is registered in config', $run->findingsOf('registration'));
    }

    public function testTheFindingOfAConfigRouteNamesTheRuleAndTheAttributeToDeclare(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_yaml:\n    path: /from-yaml\n    controller: ".self::CONTROLLER."\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_yaml" (path /from-yaml) of '.self::CONTROLLER.'::__invoke is registered in config, but a route of an Intakt\ class is registered with Symfony\'s #[Route] attribute: declare #[Route(\'/from-yaml\', name: \'probe_by_yaml\')] on that controller and remove the route from config.'], $result->findings);
    }

    public function testARouteOfAnApplicationClassRegisteredInPhpConfigFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_by_php', '/from-php')->controller('".self::CONTROLLER."::raw');\n};\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_php" (path /from-php) of '.self::CONTROLLER.'::raw is registered in config', $run->findingsOf('registration'));
    }

    public function testAConfigRouteWithAnAttributeRoutesNameAndPathButAnotherMethodFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: ".self::CONTROLLER."::raw\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" (path /probe) of '.self::CONTROLLER.'::raw is registered in config', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingItsControllerByServiceIdFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_service:\n    path: /from-service\n    controller: probe.show\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_service" (path /from-service) of '.self::CONTROLLER.'::__invoke is registered in config', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingItsControllerByABackslashedServiceIdFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_backslash:\n    path: /from-backslash\n    controller: '\\probe.show::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_by_backslash" (path /from-backslash) of '.self::CONTROLLER.'::raw is registered in config', $run->findingsOf('registration'));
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
        self::assertStringContainsString('Route "probe_factory" (path /edge) of '.self::CONTROLLER.'::__invoke is registered in config', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAServiceWhoseFactoryThrowsFailsTheGateWithItsError(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $source = str_replace('$container->services()->set(', "\$container->services()->set('probe.broken', 'Fixture\\Kernel')->factory([self::class, 'makeController'])->public();\n        \$container->services()->set(", (string) file_get_contents($kernel));
        $factory = "public static function makeController(): never\n    {\n        throw new \\RuntimeException('factory broke: fixture error');\n    }\n\n    protected function configureRoutes";
        $sandbox->write('src/Kernel.php', str_replace('protected function configureRoutes', $factory, $source));
        $sandbox->write('config/routes/probe.yaml', "probe_broken:\n    path: /broken\n    controller: probe.broken\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('the controller services that routes name could not be built in the booted console, so the class each serves cannot be told: debug:router exited with 1: service probe.broken cannot be built: factory broke: fixture error', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAFunctionThatSharesAnApplicationServiceIdPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $sandbox->write('src/Kernel.php', str_replace("'probe.show'", "'fixture_vendor_endpoint'", (string) file_get_contents($kernel)));
        $console = $sandbox->root.'/bin/console';
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', "function fixture_vendor_endpoint(): string\n{\n    return 'vendor';\n}\n\$input = new ArgvInput();", (string) file_get_contents($console)));
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: fixture_vendor_endpoint\n");

        $run = $sandbox->check('--only=registration');

        self::assertStringContainsString("'fixture_vendor_endpoint'", (string) file_get_contents($kernel));
        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteNamingAFunctionThatSharesTheIdOfAServiceWithAThrowingFactoryPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $source = str_replace('$container->services()->set(', "\$container->services()->set('Fixture\\\\endpoint', \\stdClass::class)->factory([self::class, 'unusedFactory'])->public();\n        \$container->services()->set(", (string) file_get_contents($kernel));
        $factory = "public static function unusedFactory(): never\n    {\n        throw new \\RuntimeException('unused factory was called');\n    }\n\n    protected function configureRoutes";
        $sandbox->write('src/Kernel.php', str_replace('protected function configureRoutes', $factory, $source)."\nfunction endpoint(): string\n{\n    return 'served';\n}\n");
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: 'Fixture\\endpoint'\n");

        $run = $sandbox->check('--only=registration');

        self::assertStringContainsString('unusedFactory', (string) file_get_contents($kernel));
        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteOfAVendorControllerPassesTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "vendor_redirect:\n    path: /old\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController\n    defaults:\n        path: /probe\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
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

    public function testAConfigRouteOfAClassTheConsoleCannotLoadFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_gone:\n    path: /gone\n    controller: Intakt\\Core\\Probe\\UseCase\\Gone\\GoneController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_gone" (path /gone) is served by Intakt\Core\Probe\UseCase\Gone\GoneController, which the booted console cannot load', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAnApplicationControllerByAClassAliasOutsideTheNamespaceFailsTheGate(): void
    {
        $sandbox = $this->attributeSandbox();
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        $sandbox->write('src/ShowProbeController.php', file_get_contents($controller)."\nclass_alias(ShowProbeController::class, 'Fixture\\ControllerAlias');\n");
        $sandbox->write('config/routes/probe.yaml', "probe_config_alias:\n    path: /from-alias\n    controller: 'Fixture\\ControllerAlias::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_config_alias" (path /from-alias) of Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController::raw is registered in config', $run->findingsOf('registration'));
    }

    public function testAConsoleWhoseAttributeReadingBootFailsFailsTheGateWithItsFirstErrorLine(): void
    {
        $sandbox = $this->attributeSandbox();
        $console = $sandbox->root.'/bin/console';
        $failWhenHooked = "if ('' !== ini_get('auto_prepend_file')) {\n    fwrite(STDERR, \"attribute boot failed: fixture error\\n\");\n    exit(1);\n}\n\$input = new ArgvInput();";
        $sandbox->write('bin/console', str_replace('$input = new ArgvInput();', $failWhenHooked, (string) file_get_contents($console)));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: debug:router exited with 1: attribute boot failed: fixture error', $run->findingsOf('registration'));
    }

    public function testAConsoleThatDoesNotBootFailsTheGateWithItsFirstErrorLine(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('src/Kernel.php', "<?php\nfwrite(STDERR, \"kernel broke: no bundle\\n\");\nexit(1);\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:router exited with 1: kernel broke: no bundle', $run->findingsOf('registration'));
    }

    public function testAConsoleThatPrintsNoJsonFailsTheGateWithItsErrorLine(): void
    {
        $sandbox = $this->attributeSandbox();
        $sandbox->write('bin/console', "<?php\nfwrite(STDERR, \"boom: kernel broke\\n\");\necho 'not json';\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('debug:router printed no route list in JSON, so the routes cannot be read: boom: kernel broke', $run->findingsOf('registration'));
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

    private function attributeSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('registration-attribute');
        $sandbox->useInstalledSymfony();

        return $sandbox;
    }
}
