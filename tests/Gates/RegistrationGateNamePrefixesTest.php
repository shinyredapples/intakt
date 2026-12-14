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
final class RegistrationGateNamePrefixesTest extends RegistrationGateTestCase
{
    private const string LOST = 'Attribute route "probe_show_probe" was replaced, and the gate cannot tell the final name of the route in its place, so that route cannot be judged: a route registered in config may not replace one an attribute import loaded. Remove the route from config, or give it a name of its own and declare #[Route] on its controller method.';
    private const string PREFIXED_IMPORT = "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\n    name_prefix: p_\n";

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
}
