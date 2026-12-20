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
final class RegistrationGatePathsTest extends RegistrationGateTestCase
{
    #[DataProvider('attributesThatDeclareSeveralPaths')]
    public function testAnAttributeRouteWhosePathIsPrefixedOrLocalizedPassesTheGate(string $search, string $replacement, string $route): void
    {
        $sandbox = $this->routeSandbox();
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
        yield 'a localized path that holds the locale' => ["#[Route('/probe', ", "#[Route(['en' => '/{_locale}/probe'], ", 'probe_show_probe.en'];
    }

    public function testAnAttributeRouteWithANumericNamePassesTheGate(): void
    {
        $sandbox = $this->routeSandbox();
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

    private function sandboxWithAttributePath(string $path): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $parameters = ['probe_path' => '/configured', 'probe_number' => 7, 'probe_inline' => '{id<\d+>}', 'probe_list' => ['/probe'], 'env(PROBE_SECRET)' => self::MARKER, 'probe_env' => '%env(PROBE_SECRET)%'];
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', 'array_map($container->parameters()->set(...), array_keys('.var_export($parameters, true).'), '.var_export($parameters, true).");\n        \$container->services()->set(");
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "'/probe',", var_export($path, true).',');

        return $sandbox;
    }
}
