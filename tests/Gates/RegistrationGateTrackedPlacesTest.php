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

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteEndingWithTheNameOfAnAttributeRouteALoaderCopiedWithoutAliasesFailsTheGateAsLostByItsSuffix(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$this->import(__DIR__.'/ShowProbeController.php', 'attribute')->all() as \$name => \$route) {\n            \$routes->add(\$name, \$route);\n        }\n\n        return \$routes;");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        self::assertContains(sprintf(self::LOST, 'p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteReplacingTheCopyALoaderMadeWithoutAliasesBesideTheIntactImportFailsTheGateAsLost(): void
    {
        $sandbox = $this->sandboxCopyingAnImportUnderAPrefix();
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'p_probe_show_probe_raw'), sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe_raw'), sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe')], $findings);
    }

    public function testACopyALoaderMadeWithoutAliasesBesideTheIntactImportFailsTheGateClosedOnTheCopiesAlone(): void
    {
        $findings = $this->sandboxCopyingAnImportUnderAPrefix()->gateResult(new RegistrationGate())->findings;

        self::assertSame([sprintf(self::UNVERIFIED, 'p_probe_show_probe'), sprintf(self::UNVERIFIED, 'p_probe_show_probe_raw'), sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe'), sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe_raw')], $findings);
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

    public function testAControllerlessRouteAtAPrefixedNameWhoseMarkedAliasConfigRenamedOntoASecondImportOfTheSameClassFailsTheGate(): void
    {
        // Because a place counts as tracked only where it serves the very route object it recorded, and the second import serves a copy, this fails closed as lost: stricter than the accepted boundary of the owner's decision 2 of 2026-12-20 asks, a false lost that does not block.
        $sandbox = $this->routeSandbox();
        $sandbox->write('src/VendorProbe.php', <<<'PHP'
            <?php
            namespace Vendor;
            use Symfony\Component\Routing\Attribute\Route;
            final class VendorProbe
            {
                #[Route('/vendor', name: 'vendor_probe')]
                public function __invoke(): void
                {
                }
            }
            PHP);
        $sandbox->write('config/routes/vendor.php', <<<'PHP'
            <?php
            $file = __DIR__.'/../../src/VendorProbe.php';
            require_once $file;
            $routes = $loader->import($file, 'attribute');
            foreach ($routes->getAliases() as $name => $alias) {
                if (str_contains($name, "\0")) {
                    $routes->remove($name);
                    $routes->addAlias('x_'.$name, $alias->getId());
                }
            }
            $routes->add('vendor_probe', new \Symfony\Component\Routing\Route('/replacement'));
            $second = $loader->import($file, 'attribute');
            $second->addNamePrefix('x_');
            $routes->addCollection($second);
            $routes->addNamePrefix('p_');

            return $routes;
            PHP);

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'p_vendor_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAControllerlessRouteAtTheOriginalNameOfARouteWhoseMarkedAliasConfigRenamedOntoTheSameObjectUnderASecondNamePasses(): void
    {
        // Because the final routes and aliases equal those of an honest route file (an import under addNamePrefix('x_'), a separate config route vendor_probe, and p_ over both), which must pass like legacy_probe_show_probe, and the recorded object is still served at p_x_vendor_probe, this passes by design: an accepted boundary (owner's decision 2 of 2026-12-20).
        $sandbox = $this->routeSandbox();
        $sandbox->write('src/VendorProbe.php', <<<'PHP'
            <?php
            namespace Vendor;
            use Symfony\Component\Routing\Attribute\Route;
            final class VendorProbe
            {
                #[Route('/vendor', name: 'vendor_probe')]
                public function __invoke(): void
                {
                }
            }
            PHP);
        $sandbox->write('config/routes/vendor.php', <<<'PHP'
            <?php
            $file = __DIR__.'/../../src/VendorProbe.php';
            require_once $file;
            $routes = $loader->import($file, 'attribute');
            foreach ($routes->getAliases() as $name => $alias) {
                if (str_contains($name, "\0")) {
                    $routes->remove($name);
                    $routes->addAlias('x_'.$name, $alias->getId());
                }
            }
            $routes->add('x_vendor_probe', $routes->get('vendor_probe'));
            $routes->add('vendor_probe', new \Symfony\Component\Routing\Route('/replacement'));
            $routes->addNamePrefix('p_');

            return $routes;
            PHP);

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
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

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'show'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testARouteWithoutAControllerOverACopyASecondImportMovedToAnUnrelatedNameFailsTheGateClosedBesideTheIntactImport(): void
    {
        // Because a place counts as tracked only where it serves the very route object it recorded, and this final state equals one where config renamed the second import's marked alias onto the first import's place, the moved copy counts as lost although the kernel's import still serves the attribute route.
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/move.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$route = \$routes->get('probe_show_probe');\n\$routes->remove('probe_show_probe');\n\$routes->add('show', \$route);\n\$routes->add('show', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\nreturn \$routes;\n");
        self::assertSame('/probe', $this->listedPathIn($sandbox));

        self::assertSame([sprintf(self::LOST_ANYWHERE, 'show')], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnotherClassDeclaringTheNameOfARouteALoaderMovedToAnUnrelatedNameHidesNoConfigRouteOverIt(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        file_put_contents($sandbox->root.'/src/ShowProbeController.php', "\nfinal class Second\n{\n    #[Route('/second', name: 'probe_show_probe')]\n    public function __invoke(): void\n    {\n    }\n}\n", FILE_APPEND);
        $second = str_replace('ShowProbeController', 'Second', self::CONTROLLER);
        $sandbox->write('config/routes/moved.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$route = \$routes->get('probe_show_probe');\n\$routes->remove('probe_show_probe');\n\$routes->add('show', \$route);\n\$routes->add('show', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\$routes->addCollection(\$loader->import('".str_replace('\\', '\\\\', $second)."', 'attribute'));\n\nreturn \$routes;\n");

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'show'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAConfigRouteOverACloneALoaderMadeUnderAnUnrelatedNameBesideTheIntactOriginalFailsTheGateAsLost(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/cloned.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('show', clone \$routes->get('probe_show_probe'));\n\$routes->add('show', new \\Symfony\\Component\\Routing\\Route('/replacement'));\n\nreturn \$routes;\n");

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'show'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAVendorRouteOverTheOnlyCopyOfARouteALoaderRenamedKeepingItsAliasesFailsTheGateAsLost(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$imported = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$imported->all() as \$name => \$route) {\n            \$routes->add('p_'.\$name, \$route);\n        }\n        foreach (\$imported->getAliases() as \$name => \$alias) {\n            \$routes->addAlias(\$name, \$alias->getId());\n        }\n\n        return \$routes;");
        $sandbox->write('config/routes/probe.yaml', self::vendorRouteAt('p_probe_show_probe'));

        self::assertContains(sprintf(self::LOST_ANYWHERE, 'p_probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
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

    public function testARouteWhoseMethodsAloneDifferWhenTheGateFollowsCopiesFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/methods.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', methods: \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? ['GET'] : ['POST']));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because debug:router itself encodes the defaults as JSON when the gate lists the routes, a jsonSerialize() would run in Symfony's own command, not in the gate's digest.
    public function testAnObjectARouteHoldsIsComparedBetweenTheLoadsWithoutRunningAMethodOfIt(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/held.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$followed = \\Symfony\\Component\\Routing\\Route::class !== \$routes->get('probe_show_probe')::class;\nif (!class_exists('HeldValue', false)) {\n    final class HeldValue implements \\Stringable\n    {\n        public function __serialize(): array\n        {\n            throw new \\RuntimeException('__serialize ran');\n        }\n\n        public function __toString(): string\n        {\n            throw new \\RuntimeException('__toString ran');\n        }\n    }\n}\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => new HeldValue()]));\n\nreturn \$routes;\n");

        self::assertSame([], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testObjectsOfOneClassWithDifferentStateDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/held.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$followed = \\Symfony\\Component\\Routing\\Route::class !== \$routes->get('probe_show_probe')::class;\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => (object) ['state' => \$followed ? 1 : 2]]));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnArrayShapedLikeAnObjectAndTheObjectDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/held.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$followed = \\Symfony\\Component\\Routing\\Route::class !== \$routes->get('probe_show_probe')::class;\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => \$followed ? (object) [] : ['object', \\stdClass::class, []]]));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testRoutesThatDifferOnly65LevelsDeepDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/deep.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$deep = \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? 1 : 2;\nfor (\$level = 0; \$level < 65; ++\$level) {\n    \$deep = [\$deep];\n}\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => \$deep]));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testAnObjectOfAnInternalClassFailsTheGateClosed(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/held.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => new \\ArrayObject([1])]));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testDefaultsThatDifferOnlyInTheirIntegerKeysDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/keys.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', [\\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? 1 : 2 => 'value']));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testARouteWhoseOnlyDifferenceIsAStringJsonCannotHoldDiffersBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/bytes.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? \"\\xFF\" : \"\\xFE\"]));\n\nreturn \$routes;\n");

        self::assertContains(self::DIFFERS, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because compiling a route removes a locale requirement its defaults repeat after it compiled the host with it, a route whose host requirement alone differs differs only before compiling.
    public function testARouteWhoseHostRequirementAloneDiffersBetweenTheLoadsDiffers(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/host.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['_locale' => 'en', '_canonical_route' => 'show'], \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? ['_locale' => 'en'] : [], host: '{_locale}.example.test'));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    public function testReferencesThatDifferOnlyInWhichValueTheirFirstOccurrenceHoldsDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, '');
        $sandbox->write('config/routes/references.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n[\$a, \$b] = [1, 2];\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? [&\$a, 2, &\$a] : [1, &\$b, &\$b]]));\n\nreturn \$routes;\n");

        self::assertSame([self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because two answers without a digest would compare equal, a route file that empties the digest list of the hook's answer after the hook wrote it fails the gate closed.
    public function testAnAnswerWithoutExactlyOneDigestOfTheLoadedRoutesFailsTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/emptied.php', <<<'PHP'
            <?php
            register_shutdown_function(static function (): void {
                $answer = dirname((string) ini_get('auto_prepend_file')).'/declared.json';
                $read = is_file($answer) ? json_decode((string) file_get_contents($answer), true) : null;
                if (is_array($read) && array_key_exists('loaded', $read)) {
                    $read['loaded'] = [];
                    file_put_contents($answer, json_encode($read));
                }
            });

            return new \Symfony\Component\Routing\RouteCollection();
            PHP);

        self::assertSame([self::UNREADABLE.'the answer holds no list of imported classes, of routes that name no controller, of config routes that replace or may replace an attribute route, of attribute loads the gate did not watch, of routes that changed between loads or of exactly one digest of the loaded routes'], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    private function sandboxCopyingAnImportUnderAPrefix(): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $this->importControllerWith($sandbox, "\$routes->import('own', 'own');");
        $this->addOwnLoader($sandbox->root.'/src/Kernel.php', "\$imported = \$this->import(__DIR__.'/ShowProbeController.php', 'attribute');\n        \$routes = new \\Symfony\\Component\\Routing\\RouteCollection();\n        \$routes->addCollection(\$imported);\n        \$copy = new \\Symfony\\Component\\Routing\\RouteCollection();\n        foreach (\$imported->all() as \$name => \$route) {\n            \$copy->add(\$name, clone \$route);\n        }\n        \$copy->addNamePrefix('p_');\n        \$copy->addPrefix('/p');\n        \$routes->addCollection(\$copy);\n\n        return \$routes;");

        return $sandbox;
    }
}
