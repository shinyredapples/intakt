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
    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGate(string $route): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n".$route);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REFUSED_BY_THE_ROUTE_COMPILER], $result->findings);
    }

    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGateWhenItsDefaultServiceCannotBeBuilt(): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", "throw new \\RuntimeException('unused default');");
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n    path: '/{_controller}/tail'\n    controller: probe.hidden::count\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame([self::REFUSED_BY_THE_ROUTE_COMPILER], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function routesWhosePathHoldsTheController(): iterable
    {
        yield 'a requirement and no default' => ["    path: /{_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'an inline requirement' => ["    path: '/{_controller<probe\\.show::raw>}'\n"];
        yield 'an important variable' => ["    path: /{!_controller}\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'a default of a vendor controller' => ["    path: /{_controller}\n    controller: ArrayObject\n    requirements: {_controller: 'probe\\.show::raw'}\n"];
        yield 'a default of a function' => ["    path: /x/{_controller}\n    controller: strlen\n"];
        yield 'a host and no default' => ["    path: /h\n    host: '{_controller}'\n    requirements: {_controller: 'probe\\.show'}\n"];
        yield 'a host and a default of a vendor controller' => ["    path: /h\n    host: '{_controller}.localhost'\n    controller: ArrayObject\n"];
    }
}
