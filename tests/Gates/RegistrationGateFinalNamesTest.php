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
final class RegistrationGateFinalNamesTest extends RegistrationGateTestCase
{
    public function testAVendorRouteThatReplacesTheNamePrefixedNameOfAnAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix('p_');");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        self::assertContains(self::replacementOf('p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteAtTheUnusedBareNameOfANamePrefixedImportFailsTheGateByItsRecordedName(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->namePrefix('p_');");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('probe_show_probe'));

        // Because config can read and rename the aliases the final-name check follows, the check by recorded name stays, so a route at the bare name fails closed.
        self::assertContains(self::replacementOf('probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testControllerlessRoutesThatReplaceBothRoutesInsideAnEnclosingNamePrefixFailTheGateBesideABareImport(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /replaced\nprobe_show_probe_raw:\n    path: /replaced/raw\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([self::replacementOf('p_probe_show_probe'), self::replacementOf('p_probe_show_probe_raw')], $findings);
    }

    public function testControllerlessRoutesThatReplaceBothRoutesInsideAnEnclosingLocalizedPrefixFailTheGateBesideABareImport(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->prefix(['en' => '/en']);\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /replaced\nprobe_show_probe_raw:\n    path: /replaced/raw\n");

        // Because a localized prefix renames each route to its name, a dot and the locale while the gate's aliases keep their names, the bare import's routes at those names hide nothing.
        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([self::replacementOf('probe_show_probe.en'), self::replacementOf('probe_show_probe_raw.en')], $findings);
    }

    public function testTheRoutesOfAnImportUnderALocalizedPrefixAreNoReplacements(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->prefix(['en' => '/en', 'de' => '/de']);");

        // Because no #[Route] declares the localized names, the check by recorded name refuses them as unverified, which names the route in place of a replacement the final-name check may add.
        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'probe_show_probe.en'), sprintf(self::UNVERIFIED, 'probe_show_probe.de'), sprintf(self::UNVERIFIED, 'probe_show_probe_raw.en'), sprintf(self::UNVERIFIED, 'probe_show_probe_raw.de')], $findings);
    }

    // Because Symfony clones each route under a localized prefix, the final-name check counts the clones as configured routes at the place's localized names; a vendor controller, which no #[Route] check refuses first, shows that the gate then refuses them as replacements and fails closed.
    public function testTheRoutesOfAVendorClassImportedUnderALocalizedPrefixFailTheGateClosedAsReplacements(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('src/VendorProbeController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Vendor\Probe;

            use Symfony\Component\HttpFoundation\Response;
            use Symfony\Component\Routing\Attribute\Route;

            final class VendorProbeController
            {
                #[Route('/vendor', name: 'vendor_probe')]
                public function __invoke(): Response
                {
                    return new Response('vendor');
                }
            }

            PHP);
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "require_once __DIR__.'/ShowProbeController.php';", "require_once __DIR__.'/ShowProbeController.php';\nrequire_once __DIR__.'/VendorProbeController.php';");
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes->import(__DIR__.'/VendorProbeController.php', 'attribute')->prefix(['en' => '/en', 'de' => '/de']);");

        self::assertSame([self::replacementOf('vendor_probe.en'), self::replacementOf('vendor_probe.de')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    #[DataProvider('replacementsUnderAnImportThatSetsTheCanonicalRoute')]
    public function testAnImportDefaultForTheCanonicalRouteHidesNoReplacement(string $import, string $replacement, string $name): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, $import);
        $sandbox->write('config/routes/probe.yaml', $replacement);

        self::assertContains(self::replacementOf($name), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function replacementsUnderAnImportThatSetsTheCanonicalRoute(): iterable
    {
        $import = "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute')->defaults(['_canonical_route' => 'other_probe_show_probe'])";

        yield 'a prefixed controllerless replacement' => [$import."->namePrefix('p_');", "p_probe_show_probe:\n    path: /replaced\n", 'p_probe_show_probe'];
        yield 'a bare-name vendor replacement' => [$import.';', self::vendorRouteAt('probe_show_probe'), 'probe_show_probe'];
    }

    #[DataProvider('canonicalRoutesOfARouteAddedOnceMore')]
    public function testAVendorRouteAtTheNameOfAnAttributeRouteThatStillServesUnderASecondNameFailsTheGate(string $canonical, string $attributeDefaults): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe')]", "name: 'probe_show_probe'".$attributeDefaults.')]');
        $sandbox->write('config/routes/again.php', "<?php\n\$attribute = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n".$canonical."\$attribute->add('probe_again', \$attribute->get('probe_show_probe'));\n\nreturn \$attribute;\n");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('probe_show_probe'));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function canonicalRoutesOfARouteAddedOnceMore(): iterable
    {
        yield 'no canonical route' => ['', ''];
        yield 'a canonical route the attribute declares' => ['', ", defaults: ['_canonical_route' => 'other_probe_show_probe']"];
        yield 'a canonical route the import defaults set' => ["\$attribute->addDefaults(['_canonical_route' => 'other_probe_show_probe']);\n", ''];
    }

    public function testASiblingAddedOnceMoreUnderASecondNameHidesNoReplacementAtTheDisplacedRoutesPrefixedName(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import(__DIR__.'/../config/again/probe.php')->namePrefix('p_');");
        $sandbox->write('config/again/probe.php', "<?php\n\$attribute = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$attribute->add('probe_sibling', \$attribute->get('probe_show_probe_raw'));\n\nreturn \$attribute;\n");
        $sandbox->write('config/routes/probe.yaml', "p_probe_show_probe:\n    path: /replaced\n");

        self::assertContains(self::replacementOf('p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }
}
