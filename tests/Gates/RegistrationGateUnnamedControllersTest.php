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
final class RegistrationGateUnnamedControllersTest extends RegistrationGateTestCase
{
    #[DataProvider('objectsWithoutAClassName')]
    public function testAConfigRouteServedByAnObjectThatNamesNoClassFailsTheGate(string $class, string $factoryBody): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.unnamed', ".$class.")->factory([self::class, 'makeController'])", $factoryBody);
        $sandbox->write('config/routes/probe.yaml', "probe_show_probe:\n    path: /probe\n    controller: probe.unnamed\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('Route "probe_show_probe" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method', $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function objectsWithoutAClassName(): iterable
    {
        yield 'a closure of another application method' => ['\Closure::class', 'return new \\'.self::CONTROLLER.'()->raw(...);'];
        yield 'a closure of the method the attribute is on' => ['\Closure::class', 'return new \\'.self::CONTROLLER.'()->__invoke(...);'];
        yield 'a closure of no application class' => ['\Closure::class', 'return strlen(...);'];
        yield 'an anonymous class' => ['\stdClass::class', 'return new class { public function __invoke(): void {} };'];
    }

    #[DataProvider('controllersThatNameNoClassAndMethod')]
    public function testARouteWhoseControllerNamesNoClassAndMethodFailsTheGate(string $controller): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nuse ".self::CONTROLLER.";\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('probe_unnamed', '/unnamed')->defaults(['_controller' => ".$controller."]);\n};\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_unnamed" is served by a closure, an object of an anonymous class, one set at run time or a controller that names no class and method, so its #[Route] attributes cannot be read: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function controllersThatNameNoClassAndMethod(): iterable
    {
        yield 'an application method as a first-class callable' => ['new ShowProbeController()->raw(...)'];
        yield 'a closure' => ['static function (): void {}'];
        yield 'an invokable object' => ['new ShowProbeController()'];
        yield 'an invokable object with public properties' => ["new class { public string \$a = 'a'; public string \$b = 'b'; public function __invoke(): void {} }"];
        yield 'an array of an object and a method' => ["[new ShowProbeController(), 'raw']"];
        yield 'an array of a class and a closure' => ['[ShowProbeController::class, strlen(...)]'];
        yield 'an array of one string' => ['[ShowProbeController::class]'];
        yield 'an array of three strings' => ["[ShowProbeController::class, 'raw', 'x']"];
        yield 'an array with names for keys' => ["['class' => ShowProbeController::class, 'method' => 'raw']"];
        yield 'an empty array' => ['[]'];
        yield 'a nested array' => ["[[ShowProbeController::class, 'raw']]"];
        yield 'null' => ['null'];
        yield 'an integer' => ['7'];
        yield 'a float' => ['0.5'];
        yield 'a boolean' => ['false'];
        yield 'an object that serializes to the name of a function' => ["new class implements \JsonSerializable, \Stringable { public function jsonSerialize(): string { return in_array('--help', \$_SERVER['argv'], true) ? throw new \LogicException() : 'strlen'; } public function __toString(): string { throw new \LogicException(); } public function __invoke(): void { throw new \LogicException(); } }"];
        yield 'an object that serializes to a list of two strings' => ["new class implements \JsonSerializable { public function jsonSerialize(): array { return ['Vendor\\\\Endpoint', 'raw']; } public function __invoke(): void {} }"];
        yield 'an object with two strings under 0 and 1' => ["(object) ['Vendor\\\\Endpoint', 'raw']"];
        yield 'an enum case, listed as a class and a method' => ['\RoundingMode::HalfEven'];
        yield 'an array of an enum case and a method' => ["[\RoundingMode::HalfEven, 'raw']"];
    }

    public function testANumericRouteServedByAnObjectThatSerializesToAServiceIdIsRefusedWithoutBuildingTheService(): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.throwing', \\stdClass::class)->factory([self::class, 'makeController'])", 'throw new \\LogicException();');
        $sandbox->write('config/routes/probe.php', "<?php\nreturn static function (\\Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator \$routes): void {\n    \$routes->add('123', '/numeric')->defaults(['_controller' => new class implements \\JsonSerializable { public function jsonSerialize(): string { return 'probe.throwing'; } public function __invoke(): void {} }]);\n};\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertCount(1, $result->findings, implode("\n", $result->findings));
        self::assertStringStartsWith('Route "123" is served by', $result->findings[0]);
    }

    #[DataProvider('routesWhosePathHoldsTheController')]
    public function testARouteWhosePathHoldsTheControllerVariableFailsTheGate(string $route): void
    {
        $sandbox = $this->routeSandbox();
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n".$route);

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_path" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
    }

    public function testARouteWhosePathHoldsTheControllerVariableIsNamedWhenItsDefaultServiceCannotBeBuilt(): void
    {
        $sandbox = $this->routeSandbox();
        $this->addService($sandbox, "set('probe.hidden', \\stdClass::class)->tag('container.excluded')->factory([self::class, 'makeController'])", "throw new \\RuntimeException('unused default');");
        $sandbox->write('config/routes/probe.yaml', "probe_by_path:\n    path: '/{_controller}/tail'\n    controller: probe.hidden::count\n");

        $result = $sandbox->gateResult(new RegistrationGate());

        self::assertSame(['Route "probe_by_path" takes its controller from the path or host, so what serves it cannot be told: put #[Route] on a named controller class and remove the route from config.'], $result->findings);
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
