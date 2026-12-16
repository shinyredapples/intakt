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
final class RegistrationGateTrackedPlacesTest extends RegistrationGateTestCase
{
    private const string DIFFERS = 'The routes config registers differ when the gate follows copies of attribute routes, so a config route that replaces a copy cannot be told apart: register no route by the class of a loaded route.';

    public function testAConfigRouteEndingWithTheNameOfAnAttributeRouteWhoseFinalNameALoaderHidFailsTheGateAsLost(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own')->namePrefix('p_');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$this->import(__DIR__.'/ShowProbeController.php', 'attribute')->all() as \$name => \$route) {\n            \$routes->add(\$name, \$route);\n        }\n\n        return \$routes;");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteReplacingTheCopyALoaderMadeWithoutAliasesBesideTheIntactImportFailsTheGateAsLost(): void
    {
        $sandbox = $this->sandboxCopyingAnImportUnderAPrefix();
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'p_probe_show_probe_raw'), sprintf(self::LOST, 'p_probe_show_probe'), sprintf(self::LOST, 'p_probe_show_probe_raw')], $findings);
    }

    public function testACopyALoaderMadeWithoutAliasesBesideTheIntactImportFailsTheGateClosedOnTheCopiesAlone(): void
    {
        $findings = $this->sandboxCopyingAnImportUnderAPrefix()->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'p_probe_show_probe'), sprintf(self::UNVERIFIED, 'p_probe_show_probe_raw'), sprintf(self::LOST, 'p_probe_show_probe'), sprintf(self::LOST, 'p_probe_show_probe_raw')], $findings);
    }

    public function testAConfigRouteAtTheBareNameALoaderMovedAnAttributeRouteBackToFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/moved.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$originals = \$routes->all();\n\$routes->addNamePrefix('p_');\nforeach (\$originals as \$name => \$route) {\n    \$routes->remove('p_'.\$name);\n    \$routes->add(\$name, \$route);\n}\n\$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\nreturn \$routes;\n");
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertSame([self::replacementOf('probe_show_probe')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteAtARecordedNameWhosePlaceConfigRenamedToASecondAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/renamed.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\nforeach (\$routes->getAliases() as \$name => \$alias) {\n    \$routes->remove(\$name);\n    \$routes->addAlias('x_'.\$name, \$alias->getId());\n}\n\$routes->add('x_probe_show_probe', \$routes->get('probe_show_probe_raw'));\n\$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\nreturn \$routes;\n");
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertContains(self::replacementOf('probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAControllerlessRouteAtARecordedNameWhoseMarkedAliasConfigRenamedOntoASecondAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe')]", "name: 'probe_show_probe')]\n    #[Route('/x', name: 'x_probe_show_probe')]");
        $sandbox->write('config/routes/moved.php', <<<'PHP'
            <?php
            $routes = $loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');
            $index = array_search('probe_show_probe', array_keys($routes->all()), true);
            foreach ($routes->getAliases() as $name => $alias) {
                if (str_contains($name, "\0") && str_ends_with($name, '.'.$index)) {
                    $routes->remove($name);
                    $routes->addAlias('x_'.$name, $alias->getId());
                }
            }
            $routes->add('probe_show_probe', new \Symfony\Component\Routing\Route('/replacement'));

            return $routes;
            PHP);
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertSame([self::replacementOf('probe_show_probe')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testASecondAttributeRouteAtTheStalePrefixedNameHidesNoReplacementAtTheBareNameALoaderMovedTheRouteBackTo(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "name: 'probe_show_probe')]", "name: 'probe_show_probe')]\n    #[Route('/other', name: 'p_probe_show_probe')]");
        $sandbox->write('config/routes/moved.php', <<<'PHP'
            <?php
            $routes = $loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');
            $originals = $routes->all();
            $routes->addNamePrefix('p_');
            foreach ($originals as $name => $route) {
                $routes->remove('p_'.$name);
            }
            foreach ($originals as $name => $route) {
                $routes->add($name, $route);
            }
            $routes->add('probe_show_probe', new \Symfony\Component\Routing\Route('/replacement'));

            return $routes;
            PHP);
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertSame([self::replacementOf('probe_show_probe')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteRegisteredOnlyWhenNoAliasOfTheImportDanglesFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/careful.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\nif (array_all(\$routes->getAliases(), static fn (\\Symfony\\Component\\Routing\\Alias \$alias): bool => isset(\$routes->all()[\$alias->getId()]))) {\n    \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n}\n\nreturn \$routes;\n");
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertContains(self::replacementOf('probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteOverTheOnlyCopyOfARouteALoaderMovedToAnUnrelatedNameFailsTheGateAsLost(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/moved.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$route = \$routes->get('probe_show_probe');\n\$routes->remove('probe_show_probe');\n\$routes->add('show', \$route);\n\$routes->add('show', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\nreturn \$routes;\n");

        self::assertContains(sprintf(self::LOST, 'show'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteOverTheOnlyCopyOfARouteALoaderRenamedKeepingItsAliasesFailsTheGateAsLost(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$imported = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$imported->all() as \$name => \$route) {\n            \$routes->add('p_'.\$name, \$route);\n        }\n        foreach (\$imported->getAliases() as \$name => \$alias) {\n            \$routes->addAlias(\$name, \$alias->getId());\n        }\n\n        return \$routes;");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteThatReplacesOnlyARouteOfTheExactRouteClassFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/exact.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\nif (\\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class) {\n    \$routes->add('probe_show_probe', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n}\n\nreturn \$routes;\n");
        self::assertSame('/replacement', $this->listedPathIn($sandbox));

        self::assertSame([self::REPLACEMENT, self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testRoutesThatDifferWhenTheGateFollowsCopiesOfAttributeRoutesFailTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/exact.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\nif (\\Symfony\\Component\\Routing\\Route::class !== \$routes->get('probe_show_probe')::class) {\n    \$routes->add('only_when_followed', new \\Symfony\\Component\\Routing\\Route('/followed'));\n}\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    private function sandboxCopyingAnImportUnderAPrefix(): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$imported = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->addCollection(\$imported);\n        \$copy = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$imported->all() as \$name => \$route) {\n            \$copy->add(\$name, clone \$route);\n        }\n        \$copy->addNamePrefix('p_');\n        \$copy->addPrefix('/p');\n        \$routes->addCollection(\$copy);\n\n        return \$routes;");

        return $sandbox;
    }
}
