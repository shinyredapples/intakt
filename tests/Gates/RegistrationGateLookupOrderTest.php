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
use PHPUnit\Framework\Attributes\UsesClass;

// Because a lookup, a compilation or a boot-only import may change what a later read sees, these cases pin the order the gate reads routes in: each lookup judged as it happens, the listing compiled route by route, and a name only the boot's first load serves judged by the attribute names it ends with.
#[CoversClass(RegistrationGate::class)]
#[CoversClass(RoutesUseTheirAttributes::class)]
#[UsesClass(CommandsRegisteredByAttribute::class)]
#[UsesClass(CommandDefinitions::class)]
#[UsesClass(CommandsUseTheirAttribute::class)]
#[UsesClass(BootedConsole::class)]
#[UsesClass(ConsoleErrors::class)]
#[UsesClass(ScratchDirectory::class)]
#[UsesClass(Workspace::class)]
final class RegistrationGateLookupOrderTest extends RegistrationGateTestCase
{
    private const string FALLBACK_UNVERIFIED = 'Route "fallback" of '.self::CONTROLLER.' could not be verified as an attribute route';
    private const string SUFFIX_LOST = 'Route "%s" may replace an attribute route whose final name the gate cannot tell';

    // Because a later lookup may change the route an earlier one returned, a replacement only the boot's first load registers, an exact copy of the attribute route but for its methods, is judged against the route as its own lookup found it.
    public function testABootOnlyReplacementALaterLookupMakesEqualToTheAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    if ('last' === $name) {
                        parent::get('probe_show_probe')?->setMethods('POST');
                    }

                    return parent::get($name);
                }
            PHP, "\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because reading a priority may run collection code too, a name whose lookup returns no recorded route is judged before any other call, so a priority read of an unrelated route changes no replacement judged later.
    public function testABootOnlyReplacementAPriorityReadOfAnUnrelatedRouteMakesEqualToTheAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function getPriority(string $name): ?int
                {
                    if ('first' === $name) {
                        parent::get('probe_show_probe')?->setMethods('POST');
                    }

                    return parent::getPriority($name);
                }
            PHP, "\$routes->add('first', new \\Symfony\\Component\\Routing\\Route('/first'));\n\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because a default may hold a PHP reference that later collection code writes through, each comparison is decided right after its own lookup, not on values kept until later.
    public function testABootOnlyReplacementWhoseDifferenceALaterLookupWritesAwayThroughAReferenceFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public string $source = 'attribute';

                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    if ('last' === $name) {
                        $this->source = 'config';
                    }

                    return parent::get($name);
                }
            PHP, "\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n\$routes->get('probe_show_probe')->setDefault('meta', [&\$routes->source]);\n".self::replacingOnFirstLoad("\$replacement->setDefault('meta', ['config']);"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because main reads priorities only under a recorded name, a priority read of a name whose lookup returns a recorded route runs no collection code before the check by recorded name.
    public function testABootOnlyReplacementAPriorityReadOfAnUnrecordedNameLookingUpTheAttributeRouteMakesEqualFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    return parent::get('first' === $name ? 'probe_show_probe' : $name);
                }

                public function getPriority(string $name): ?int
                {
                    if ('first' === $name) {
                        parent::get('probe_show_probe')?->setMethods('POST');
                    }

                    return parent::getPriority($name);
                }
            PHP, "\$routes->add('first', new \\Symfony\\Component\\Routing\\Route('/first'));\n\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because main reads no priority of the boot's collection under an unrecorded name, such a read cannot undo the replacement the boot's first load registered before the check by recorded name.
    public function testABootOnlyReplacementTheBootCollectionsPriorityReadOfAnUnrecordedNameUndoesFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    return parent::get('first' === $name ? 'probe_show_probe' : $name);
                }

                public function getPriority(string $name): ?int
                {
                    if ('first' === $name) {
                        parent::get('probe_show_probe')?->setMethods([]);
                    }

                    return parent::getPriority($name);
                }
            PHP, "\$routes->add('first', new \\Symfony\\Component\\Routing\\Route('/first'));\n\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because main reads no alias before its check by recorded name, reading the aliases cannot make a replacement equal to the attribute route first.
    public function testABootOnlyReplacementReadingTheAliasesMakesEqualToTheAttributeRouteFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function getAliases(): array
                {
                    parent::get('probe_show_probe')?->setMethods('POST');

                    return parent::getAliases();
                }
            PHP, "\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because main lists the routes right after its check by recorded name, a priority read only the final-name checks make cannot remove a replacement from the listing.
    public function testABootOnlyReplacementAPriorityReadOfAnUnrecordedNameRemovesFromTheListingStillFailsTheGate(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    return parent::get('first' === $name ? 'probe_show_probe' : $name);
                }

                public function getPriority(string $name): ?int
                {
                    if ('first' === $name) {
                        $this->remove('probe_show_probe');
                    }

                    return parent::getPriority($name);
                }
            PHP, "\$routes->add('first', new \\Symfony\\Component\\Routing\\Route('/first'));\n\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n".self::replacingOnFirstLoad("\$replacement->setMethods('POST');"));

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because main builds the unnamed list right after its check by recorded name, reading the aliases for the final-name checks cannot turn a closure controller into a name first.
    public function testAClosureControllerReadingTheAliasesRewritesIntoANameStillFailsAsUnnamed(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public function getAliases(): array
                {
                    parent::get('x')?->setDefault('_controller', 'Symfony\Bundle\FrameworkBundle\Controller\RedirectController::urlRedirectAction');

                    return parent::getAliases();
                }
            PHP, "\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n\$routes->add('x', new \\Symfony\\Component\\Routing\\Route('/x', ['_controller' => static fn (): null => null]));", false);
        $prefix = 'Route "x" is served by a closure';

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains($prefix, array_map(static fn (string $finding): string => substr($finding, 0, strlen($prefix)), $findings), implode("\n", $findings));
    }

    // Because main reads no value of a route under an unrecorded name before it lists the routes, a getter of such a route cannot change what the listing compiles.
    public function testARouteWhoseGetterRewritesItsControllerPathIsStillListedAsMainListsIt(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox('', <<<'PHP'
            $routes->addCollection($loader->load('kernel::loadRoutes', 'service'));
            $routes->add('x', new class('/{_controller}') extends \Symfony\Component\Routing\Route {
                public function getMethods(): array
                {
                    $this->setPath('/safe');

                    return parent::getMethods();
                }
            });
            PHP);

        self::assertContains(self::UNREADABLE.'debug:router exited with 255', $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because the listing is encoded where main takes it, a PHP reference in a controller pair that a later call writes through cannot change the listed controller.
    public function testAControllerPairWhoseReferenceReadingTheAliasesRewritesIsStillListedAsMainListsIt(): void
    {
        $sandbox = $this->bootOnlyReplacementSandbox(<<<'PHP'
                public string $target = 'Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController';

                public function getAliases(): array
                {
                    $this->target = 'Symfony\Bundle\FrameworkBundle\Controller\RedirectController';

                    return parent::getAliases();
                }
            PHP, "\$routes->addCollection(\$loader->load('kernel::loadRoutes', 'service'));\n\$routes->add('x', new \\Symfony\\Component\\Routing\\Route('/x', ['_controller' => [&\$routes->target, '__invoke']]));", false);
        $prefix = 'Route "x" of '.self::CONTROLLER.' could not be verified as an attribute route';

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        self::assertContains($prefix, array_map(static fn (string $finding): string => substr($finding, 0, strlen($prefix)), $findings), implode("\n", $findings));
    }

    // Because compiling a localized route writes its locale into its path, a route added from that route's compiled copy is listed with the compiled path, as the routes are compiled one after the other.
    public function testARouteAddedFromALocalizedRoutesCompiledCopyIsListedWithTheCompiledPath(): void
    {
        $sandbox = $this->routeSandbox();
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "#[Route('/probe', name: 'probe_show_probe')]", "#[Route(['en' => '/{_locale}/probe'], name: 'local')]\n    #[Route('/{_locale}/probe', name: 'fallback')]");
        $sandbox->write('config/routes/fallback.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('fallback', \$routes->get('local.en'));\n\nreturn \$routes;\n");

        self::assertContains(self::FALLBACK_UNVERIFIED, array_map(static fn (string $finding): string => substr($finding, 0, strlen(self::FALLBACK_UNVERIFIED)), $sandbox->gateResult(new RegistrationGate())->findings));
    }

    // Because a name prefix only the boot's first load applies reaches no wrapped loader, a controllerless route that load alone serves under a name ending with an attribute route's name may replace that route.
    public function testControllerlessReplacementsOfAPrefixedImportOnlyTheBootsFirstLoadRegistersFailTheGate(): void
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '    protected function configureContainer', "    private bool \$routesLoaded = false;\n\n    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n        \$this->routesLoaded = true;\n    }\n\n    protected function configureContainer");
        $this->replaceIn($kernel, "'glob');\n", "'glob');\n        if (!\$this->routesLoaded) {\n            \$routes->import(__DIR__.'/../config/first-load/*.{php,yaml}', 'glob');\n        }\n");
        $sandbox->write('config/first-load/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->import(__DIR__.'/../nested/probe.yaml')->namePrefix('p_');\n};\n");
        $sandbox->write('config/nested/probe.yaml', "probe_import:\n    resource: ../../src/ShowProbeController.php\n    type: attribute\nprobe_show_probe:\n    path: /replaced\nprobe_show_probe_raw:\n    path: /replaced/raw\n");

        $findings = $sandbox->gateResult(new RegistrationGate())->findings;

        foreach (['p_probe_show_probe', 'p_probe_show_probe_raw'] as $name) {
            $prefix = sprintf(self::SUFFIX_LOST, $name);
            self::assertContains($prefix, array_map(static fn (string $finding): string => substr($finding, 0, strlen($prefix)), $findings), implode("\n", $findings));
        }
    }

    // Because the boot's first load is the only one that replaces the attribute route probe_show_probe, the replacement is a clone of it that $change changes, added on the first load alone.
    private static function replacingOnFirstLoad(string $change): string
    {
        return "if (0 === \$loads++) {\n    \$replacement = clone \$routes->get('probe_show_probe');\n    ".$change."\n    \$routes->add('probe_show_probe', \$replacement);\n}\n";
    }

    // Because the routing component's router takes its routes from a closure, the kernel's boot() loads (with $bootLoads) a collection of the class whose members $collection declares, where $loading fills it ($loads counts the loads), and every load ends with a route named last.
    private function bootOnlyReplacementSandbox(string $collection, string $loading, bool $bootLoads = true): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.router', \\Symfony\\Component\\Routing\\Router::class)->factory([self::class, 'componentRouter'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('routing.loader')]);\n        \$container->services()->alias('router', 'fixture.router')->public();");
        $this->replaceIn($kernel, '    protected function configureContainer', sprintf(<<<'PHP'
            %s
                public static function componentRouter(\Symfony\Component\Config\Loader\LoaderInterface $loader): \Symfony\Component\Routing\Router
                {
                    return new \Symfony\Component\Routing\Router(new \Symfony\Component\Routing\Loader\ClosureLoader(), static function () use ($loader): \Symfony\Component\Routing\RouteCollection {
                        static $loads = 0;
                        $routes = new class extends \Symfony\Component\Routing\RouteCollection {
            %s
                        };
            %s
                        $routes->add('last', new \Symfony\Component\Routing\Route('/last'));

                        return $routes;
                    });
                }

                protected function configureContainer
            PHP, $bootLoads ? "public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n    }\n" : '', $collection, $loading));

        return $sandbox;
    }
}
