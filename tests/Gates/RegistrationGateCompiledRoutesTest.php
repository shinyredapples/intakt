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

// Because the routing component's router takes its collection from a closure the kernel owns, these cases shape the collection the router serves: one that answers a lookup with another route, one shared by every load, and one whose routes the loader compiled.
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
final class RegistrationGateCompiledRoutesTest extends RegistrationGateTestCase
{
    // Because the cases below import the controller a second time beside the kernel's own import, whose routes are then served nowhere, their config route is also lost anywhere.
    private const string DIFFERS = 'The routes config registers differ when the gate follows copies of attribute routes, so a config route that replaces a copy cannot be told apart: register no route by the class of a loaded route.';

    // Because the check by recorded name judges the route a lookup of each first-load name returns, a collection whose lookup answers with a config route hides no replacement behind the attribute route its listing holds.
    public function testAConfigRouteALookupReturnsInsteadOfTheListedAttributeRouteFailsTheGateWhenBootLoadsRoutes(): void
    {
        $sandbox = $this->componentRouterSandbox(<<<'PHP'
            $routes = new class extends \Symfony\Component\Routing\RouteCollection {
                public function get(string $name): ?\Symfony\Component\Routing\Route
                {
                    return parent::get('probe_show_probe' === $name ? 'legacy_probe_show_probe' : $name);
                }
            };
            $routes->addCollection($loaded);

            return $routes;
            PHP, true);
        $sandbox->write('config/routes/legacy.yaml', "legacy_probe_show_probe:\n    path: /legacy\n");

        self::assertContains(self::REPLACEMENT, $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because compiling a route writes its locale into its path, and the boot's collection here is the reload's own, the listing reads every path before any route is compiled.
    public function testALocalePathInACollectionEveryLoadSharesIsListedAsConfigWroteIt(): void
    {
        $sandbox = $this->componentRouterSandbox(<<<'PHP'
            $shared = self::$sharedRoutes ??= new \Symfony\Component\Routing\RouteCollection();
            $shared->addCollection($loaded);
            $route = $shared->get('probe_show_probe');
            $route->setPath('/{_locale}/probe');
            $route->addDefaults(['_locale' => 'en', '_canonical_route' => 'probe_show_probe']);
            $route->setRequirement('_locale', 'en');

            return $shared;
            PHP, true);
        $this->replaceIn($sandbox->root.'/src/ShowProbeController.php', "#[Route('/probe', name: 'probe_show_probe')]", "#[Route('/en/probe', name: 'probe_show_probe')]");

        self::assertContains(sprintf(self::UNVERIFIED, 'probe_show_probe'), $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because a route keeps the host pattern it was compiled with until a value changes, a loader that compiles its routes before compiling removes the locale requirement leaves the two loads apart in that pattern alone.
    public function testARouteALoaderCompiledWhoseHostPatternAloneDiffersBetweenTheLoadsDiffers(): void
    {
        $sandbox = $this->componentRouterSandbox(<<<'PHP'
            foreach ($loaded->all() as $route) {
                $route->compile();
            }

            return $loaded;
            PHP, false);
        $sandbox->write('config/routes/host.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['_locale' => 'en', '_canonical_route' => 'show'], \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? ['_locale' => 'en'] : [], host: '{_locale}.example.test'));\n\nreturn \$routes;\n");

        self::assertSame([sprintf(self::LOST_ANYWHERE, 'probe_other'), self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because serialize() writes every resource as the number zero, a resource a route holds fails the gate closed, even the same one in both loads.
    public function testAResourceARouteHoldsFailsTheGateClosed(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/held.php', "<?php\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', options: ['held' => \\STDOUT]));\n\nreturn \$routes;\n");

        self::assertSame([sprintf(self::LOST_ANYWHERE, 'probe_other'), self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because serialize() rounds a float to serialize_precision, which a route file may lower, floats count by their bytes.
    public function testFloatsThatDifferOnlyBelowALoweredSerializePrecisionDifferBetweenTheLoads(): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/held.php', "<?php\nini_set('serialize_precision', '5');\n\$routes = \$loader->import(__DIR__.'/../../src/ShowProbeController.php', 'attribute');\n\$routes->add('probe_other', new \\Symfony\\Component\\Routing\\Route('/other', ['held' => \\Symfony\\Component\\Routing\\Route::class === \$routes->get('probe_show_probe')::class ? 0.1 : 0.10000001]));\n\nreturn \$routes;\n");

        self::assertSame([sprintf(self::LOST_ANYWHERE, 'probe_other'), self::DIFFERS], $sandbox->gateResult(new RegistrationGate())->findings);
    }

    // Because the routing component's router takes its routes from a closure, the closure gets the collection the kernel's loader loaded as $loaded and returns what $collection makes of it; with $bootLoads, the kernel's boot() loads the routes first.
    private function componentRouterSandbox(string $collection, bool $bootLoads): Sandbox
    {
        $sandbox = $this->routeSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.router', \\Symfony\\Component\\Routing\\Router::class)->factory([self::class, 'componentRouter'])->args([\\Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service('routing.loader')]);\n        \$container->services()->alias('router', 'fixture.router')->public();");
        $boot = $bootLoads ? "    public function boot(): void\n    {\n        parent::boot();\n        \$this->getContainer()->get('router')->getRouteCollection();\n    }\n\n" : '';
        $this->replaceIn($kernel, '    protected function configureContainer', "    private static ?\\Symfony\\Component\\Routing\\RouteCollection \$sharedRoutes = null;\n\n".$boot."    public static function componentRouter(\\Symfony\\Component\\Config\\Loader\\LoaderInterface \$loader): \\Symfony\\Component\\Routing\\Router\n    {\n        return new \\Symfony\\Component\\Routing\\Router(new \\Symfony\\Component\\Routing\\Loader\\ClosureLoader(), static function () use (\$loader): \\Symfony\\Component\\Routing\\RouteCollection {\n            \$loaded = \$loader->load('kernel::loadRoutes', 'service');\n".$collection."\n        });\n    }\n\n    protected function configureContainer");

        return $sandbox;
    }
}
