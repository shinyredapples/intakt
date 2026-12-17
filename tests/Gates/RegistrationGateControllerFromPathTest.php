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
final class RegistrationGateControllerFromPathTest extends RegistrationGateTestCase
{
    // Symfony's route compiler refuses a path or host variable named _controller since 8.2.2, so the console that lists the routes fails before the gate's own rule sees the route.
    private const string REFUSED_BY_THE_ROUTE_COMPILER = 'the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: debug:router exited with 255';

    #[DataProvider('routesWhosePathHoldsTheController')]
    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGate(string $route, string $refusal): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n".$route);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REFUSED_BY_THE_ROUTE_COMPILER], $result->findings);
        self::assertStringContainsString($refusal, self::routeListingFailureIn($sandbox));
    }

    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGateWhenItsDefaultServiceCannotBeBuilt(): void
    {
        $sandbox = $this->routeSandbox();
        // The factory leaves a mark before it throws, so a run that called it shows, whatever the console printed.
        $invoked = $sandbox->root.'/factory-invoked';
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", 'touch('.var_export($invoked, true).");\n        throw new \\RuntimeException('unused default');");
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n    path: '/{_controller}/tail'\n    controller: probe.hidden::count\n");

        $result = $sandbox->gateResult(new RegistrationGate());
        $failure = self::routeListingFailureIn($sandbox);

        self::assertSame([self::REFUSED_BY_THE_ROUTE_COMPILER], $result->findings);
        self::assertStringContainsString('Route pattern "/{_controller}/tail" cannot contain "_controller" as a path parameter.', $failure);
        self::assertStringNotContainsString('unused default', $failure);
        self::assertFileDoesNotExist($invoked);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routesWhosePathHoldsTheController(): iterable
    {
        yield 'a requirement and no default' => ["    path: /{_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n", 'Route pattern "/{_controller}" cannot contain "_controller" as a path parameter.'];
        yield 'an inline requirement' => ["    path: '/{_controller<probe\\.show::raw>}'\n", 'Route pattern "/{_controller}" cannot contain "_controller" as a path parameter.'];
        yield 'an important variable' => ["    path: /{!_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n", 'Route pattern "/{!_controller}" cannot contain "_controller" as a path parameter.'];
        yield 'a default of a vendor controller' => ["    path: /{_controller}\n    controller: ArrayObject\n    requirements: {_controller: 'probe\\.show::raw'}\n", 'Route pattern "/{_controller}" cannot contain "_controller" as a path parameter.'];
        yield 'a default of a function' => ["    path: /x/{_controller}\n    controller: strlen\n", 'Route pattern "/x/{_controller}" cannot contain "_controller" as a path parameter.'];
        yield 'a host and no default' => ["    path: /h\n    host: '{_controller}'\n    requirements: {_controller: 'probe\\.show'}\n", 'Route host "{_controller}" cannot contain "_controller" as a host parameter.'];
        yield 'a host and a default of a vendor controller' => ["    path: /h\n    host: '{_controller}.localhost'\n    controller: ArrayObject\n", 'Route host "{_controller}.localhost" cannot contain "_controller" as a host parameter.'];
    }

    // The gate reports only the exit code of debug:router, so the cause is read from a run of its own, which shows the route and so compiles it: the route compiler's refusal, its box lines joined.
    private static function routeListingFailureIn(Sandbox $sandbox): string
    {
        $listing = $sandbox->run('env', 'COLUMNS=500', PHP_BINARY, 'bin/console', 'debug:router', 'probe_by_path', '--env=prod', '--no-ansi', '--no-interaction');

        self::assertFalse($listing->succeeded());

        return (string) preg_replace('/\s+/', ' ', $listing->errors.$listing->output);
    }
}
