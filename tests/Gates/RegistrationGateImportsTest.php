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
final class RegistrationGateImportsTest extends RegistrationGateTestCase
{
    #[DataProvider('secondImportsOfTheController')]
    public function testASecondImportOfTheSameControllerThatReplacesNoConfigRoutePassesTheGate(string $routes): void
    {
        $sandbox = $this->routeSandbox();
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

    public function testAVendorRouteBesideASecondBareImportOfTheSameControllerFailsTheGateClosedAsLost(): void
    {
        // Because the second import's routes take the first one's names, the first import's route objects are served nowhere, which is also what config leaves when it renames a place's marked alias onto a name a second import of the class serves and replaces the route, so the place is untracked and the gate fails closed.
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nlegacy_probe_show_probe:\n    path: /legacy\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /probe}\n");

        self::assertSame([sprintf(self::LOST_ANYWHERE, 'legacy_probe_show_probe')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnAttributeRouteThatDeclaresANullCanonicalRoutePassesTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe')]", "name: 'probe_show_probe', defaults: ['_canonical_route' => null])]");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testANamePrefixedImportBesideABareImportOfTheSameClassGetsNoReplacementFinding(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute')->namePrefix('p_');\n};\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'p_probe_show_probe'), sprintf(self::UNVERIFIED, 'p_probe_show_probe_raw')], $findings);
    }

    #[DataProvider('copiesOfAnAttributeNobodyImports')]
    public function testAConfigRouteThatCopiesAnAttributeNobodyImportsFailsTheGate(string $import, string $file, string $routes): void
    {
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
        $sandbox = $this->routeSandbox();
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
}
