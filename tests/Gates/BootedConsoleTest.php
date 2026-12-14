<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Closure;
use Intakt\Gates\BootedConsole;
use Intakt\Gates\Mode;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(BootedConsole::class)]
final class BootedConsoleTest extends SandboxTestCase
{
    public function testTheParametersAreReadFromTheConsolesJsonListing(): void
    {
        $parameters = $this->parametersOf("<?php\necho in_array('--parameters', \$argv, true) ? '{\"kernel.environment\":\"prod\"}' : 'not json';\n");

        self::assertSame(['kernel.environment' => 'prod'], $parameters);
    }

    public function testAConsoleThatPrintsNoParameterListFailsWithItsErrorLine(): void
    {
        $parameters = $this->parametersOf("<?php\nfwrite(STDERR, \"boom: kernel broke\\n\");\necho 'not json';\n");

        self::assertSame('debug:container printed no parameter list in JSON, so the parameters cannot be read: boom: kernel broke', $parameters);
    }

    public function testARouteListPrintedAsAJsonListIsReadAsRoutesNamedByTheirOffsets(): void
    {
        $routes = $this->routesOf("<?php\necho '[{\"path\":\"/redirect\",\"defaults\":{}}]';\n");

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame(['0'], array_map(strval(...), array_keys($routes->all())));
    }

    public function testAJsonListWithAnElementThatIsNoRouteIsNoRouteList(): void
    {
        $routes = $this->routesOf("<?php\necho '[{\"path\":\"/redirect\",\"defaults\":{}},\"not a route\"]';\n");

        self::assertSame('debug:router printed no route list in JSON, so the routes cannot be read', $routes);
    }

    public function testValidJsonThatIsNoArrayIsNoRouteListWithoutAnErrorLine(): void
    {
        $routes = $this->routesOf("<?php\necho 'null';\n");

        self::assertSame('debug:router printed no route list in JSON, so the routes cannot be read', $routes);
    }

    public function testARouteNamedZeroInAJsonObjectIsReadAsARoute(): void
    {
        $routes = $this->routesOf("<?php\necho '{\"0\":{\"path\":\"/redirect\",\"defaults\":{}}}';\n");

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame(['0'], array_map(strval(...), array_keys($routes->all())));
    }

    public function testAnEmptyRouteListIsReadAsNoRoutes(): void
    {
        $routes = $this->routesOf("<?php\necho '[]';\n");

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame([], $routes->all());
    }

    public function testARouteWhoseHostIsNullIsNoRouteList(): void
    {
        $routes = $this->routesOf("<?php\necho '{\"probe\":{\"path\":\"/h\",\"host\":null,\"defaults\":{}}}';\n");

        self::assertSame('debug:router printed no route list in JSON, so the routes cannot be read', $routes);
    }

    public function testARouteWhoseHostIsAStringKeepsItsHost(): void
    {
        $routes = $this->routesOf("<?php\necho '{\"probe\":{\"path\":\"/h\",\"host\":\"{_controller}\",\"defaults\":{}}}';\n");

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame('{_controller}', $routes->get('probe')?->getHost());
    }

    public function testARouteListingAHookAnsweredIsReadLikeTheListingOfTheRouteCommand(): void
    {
        $routes = $this->listedRoutesOf((object) ['routes' => '{"0":{"path":"/redirect","host":"ANY","defaults":{"_controller":null}}}']);

        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame(['0'], array_map(strval(...), array_keys($routes->all())));
        self::assertTrue($routes->get('0')?->hasDefault('_controller'));
    }

    /**
     * @return iterable<string, array{stdClass}>
     */
    public static function answersWithoutARouteListing(): iterable
    {
        yield 'no listing' => [new stdClass()];
        yield 'a listing that is no JSON text' => [(object) ['routes' => ['probe' => ['path' => '/probe', 'defaults' => []]]]];
        yield 'a listing that is no valid JSON' => [(object) ['routes' => '{"probe":']];
        yield 'a listing whose route has no path' => [(object) ['routes' => '{"probe":{"defaults":{}}}']];
    }

    #[DataProvider('answersWithoutARouteListing')]
    public function testAHookAnswerWithoutAValidRouteListingIsNoRouteList(stdClass $answer): void
    {
        self::assertSame('the booted console answered no route list in JSON, so the routes cannot be read', $this->listedRoutesOf($answer));
    }

    private function listedRoutesOf(stdClass $answer): RouteCollection|string
    {
        return $this->consoleOf("<?php\n", static fn (BootedConsole $booted): RouteCollection|string => $booted->listedRoutesIn($answer));
    }

    /**
     * @return array<mixed>|string
     */
    private function parametersOf(string $console): array|string
    {
        return $this->consoleOf($console, static fn (BootedConsole $booted): array|string => $booted->parameters());
    }

    private function routesOf(string $console): RouteCollection|string
    {
        return $this->consoleOf($console, static fn (BootedConsole $booted): RouteCollection|string => $booted->routes());
    }

    /**
     * @template T
     *
     * @param Closure(BootedConsole): T $read
     *
     * @return T
     */
    private function consoleOf(string $console, Closure $read): mixed
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/console', $console);
        $cache = ScratchDirectory::create('intakt-booted-console-test');
        self::assertInstanceOf(ScratchDirectory::class, $cache);

        try {
            return $read(new BootedConsole(new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null), $cache));
        } finally {
            $cache->discard();
        }
    }
}
