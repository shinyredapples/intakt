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
#[UsesClass(CommandsRegisteredByAttribute::class)]
#[UsesClass(CommandDefinitions::class)]
#[UsesClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateControllerNamesTest extends RegistrationGateTestCase
{
    public function testAConfigRouteNamingAFunctionThatSharesAnApplicationServiceIdFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/vendor.yaml', "vendor_function:\n    path: /vendor\n    controller: phpversion\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteOfAVendorControllerPassesTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "vendor_redirect:\n    path: /old\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController\n    defaults:\n        path: /probe\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigRouteOfAClassTheConsoleCannotLoadFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_gone:\n    path: /gone\n    controller: Intakt\\Core\\Probe\\UseCase\\Gone\\GoneController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_gone" is served by a controller class the booted console cannot load', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAnApplicationControllerByAClassAliasOutsideTheNamespaceFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $controller = $sandbox->root.'/src/ShowProbeController.php';
        $sandbox->write('src/ShowProbeController.php', file_get_contents($controller)."\nclass_alias(ShowProbeController::class, 'Fixture\\ControllerAlias');\n");
        $sandbox->write('config/routes/probe.yaml', "probe_config_alias:\n    path: /from-alias\n    controller: 'Fixture\\ControllerAlias::raw'\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_config_alias" of Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController could not be verified as an attribute route', $run->findingsOf('registration'));
    }

    public function testAConfigRouteNamingAnAliasThatLoadingALaterRoutesClassDeclaresFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('src/LateController.php', "<?php\nnamespace Fixture;\nfinal class LateController\n{\n    public function __invoke(): void\n    {\n    }\n}\nclass_alias('".self::CONTROLLER."', 'Fixture\\\\LateAlias');\n");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'final class Kernel', "spl_autoload_register(static function (string \$class): void {\n    if ('Fixture\\\\LateController' === \$class) {\n        require __DIR__.'/LateController.php';\n    }\n});\n\nfinal class Kernel");
        $sandbox->write('config/routes/probe.yaml', "probe_alias:\n    path: /alias\n    controller: 'Fixture\\LateAlias::raw'\nprobe_late:\n    path: /late\n    controller: Fixture\\LateController\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_alias" of '.self::CONTROLLER.' could not be verified as an attribute route', $run->findingsOf('registration'));
    }
}
