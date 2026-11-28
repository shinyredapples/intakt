<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\RouteNamesGate;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(RouteNamesGate::class)]
final class RouteNamesGateTest extends SandboxTestCase
{
    private const string FIXTURE = 'routes-misnamed';
    private const string MISNAMED = "'dashboard_show_demo'";
    private const string CASING_CONTROLLER = "<?php\nnamespace Intakt\\Core\\Dashboard\\UseCase\\RouteCasing;\nfinal class FixtureController\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('fixture served');\n    }\n}\n";

    public function testARouteNotNamedAfterItsModuleAndUseCaseFailsTheGate(): void
    {
        $run = $this->kernelSandbox()->check('--only=routes');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteNamedAfterItsModuleAndUseCasePassesTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = $sandbox->root.'/src/Kernel.php';
        $sandbox->write('src/Kernel.php', str_replace(self::MISNAMED, "'dashboard_play_demo'", (string) file_get_contents($kernel)));

        $run = $sandbox->check('--only=routes');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('routes'), $run->output());
    }

    public function testARouteWhoseControllerIsAClassAndMethodListFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $listed = str_replace("->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "->defaults(['_controller' => ['Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController', '__invoke']])", $kernel);
        self::assertStringContainsString("'_controller' => [", $listed);
        $sandbox->write('src/Kernel.php', $listed);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseControllerIsAServiceIdFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('dashboard.play_demo', 'Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')->public();", $kernel);
        $served = str_replace("->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "->controller('dashboard.play_demo::__invoke')", $kernel);
        self::assertStringContainsString("set('dashboard.play_demo'", $served);
        self::assertStringContainsString("controller('dashboard.play_demo::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseControllerIsAHiddenServiceIdFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('.dashboard.play_demo', 'Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')->public();", $kernel);
        $served = str_replace("->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "->controller('.dashboard.play_demo::__invoke')", $kernel);
        self::assertStringContainsString("set('.dashboard.play_demo'", $served);
        self::assertStringContainsString("controller('.dashboard.play_demo::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseControllerIsAServiceAliasFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('dashboard.play_demo', 'Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController');\n        \$container->services()->alias('dashboard.first', 'dashboard.play_demo');\n        \$container->services()->alias('dashboard.demo', 'dashboard.first')->public();", $kernel);
        $served = str_replace("->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "->controller('dashboard.demo')", $kernel);
        self::assertStringContainsString("alias('dashboard.demo', 'dashboard.first')", $served);
        self::assertStringContainsString("controller('dashboard.demo')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseServiceSpellsItsClassInAnotherCaseIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', "<?php\nnamespace Intakt\\Core\\Dashboard\\UseCase\\RouteCasing;\nfinal class FixtureController\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('fixture served');\n    }\n}\n");
        $sandbox->write('vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire __DIR__.'/../src/Controller.php';\n");
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('demo.casing', 'Intakt\\Core\\Dashboard\\UseCase\\Routecasing\\FixtureController')->public();", $kernel);
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_routecasing', '/demo')->controller('demo.casing::__invoke')", $kernel);
        self::assertStringContainsString("controller('demo.casing::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_routecasing" is served by Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController, so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseServiceClassIsLoadedWhileTheKernelBootsIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', self::CASING_CONTROLLER);
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace('final class Kernel', "require_once __DIR__.'/Controller.php';\n\nfinal class Kernel", $kernel);
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('demo.casing', 'Intakt\\Core\\Dashboard\\UseCase\\Routecasing\\FixtureController')->public();", $kernel);
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_routecasing', '/demo')->controller('demo.casing::__invoke')", $kernel);
        self::assertStringContainsString("require_once __DIR__.'/Controller.php';", $served);
        self::assertStringContainsString("controller('demo.casing::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_routecasing" is served by Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController, so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteNamingItsControllerClassInAnotherCaseIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', self::CASING_CONTROLLER);
        $sandbox->write('vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire_once __DIR__.'/../src/Controller.php';\n");
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_routecasing', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\Routecasing\\FixtureController::__invoke')", $kernel);
        self::assertStringContainsString('Routecasing\FixtureController::__invoke', $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_routecasing" is served by Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController, so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteNamingItsControllerClassInTheDeclaredCasePassesTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', self::CASING_CONTROLLER);
        $sandbox->write('vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire_once __DIR__.'/../src/Controller.php';\n");
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_route_casing', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\Routecasing\\FixtureController::__invoke')", $kernel);
        self::assertStringContainsString("'dashboard_route_casing'", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->passed('routes'), $run->output());
    }

    public function testARouteWhoseControllerIsANumericServiceIdFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('123', 'Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')->public();", $kernel);
        $served = str_replace("->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "->controller('123::__invoke')", $kernel);
        self::assertStringContainsString("set('123'", $served);
        self::assertStringContainsString("controller('123::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseControllerResolvesToNoDeclaredClassFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_play_demo', '/demo')->controller('dashboard.missing::__invoke')", $kernel);
        self::assertStringContainsString("controller('dashboard.missing::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_play_demo" is served by dashboard.missing, which is no declared class and no service of one', $run->findingsOf('routes'));
    }

    public function testARouteServedThroughAClassAliasIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', self::CASING_CONTROLLER."class_alias(FixtureController::class, 'Intakt\\Core\\Dashboard\\UseCase\\RouteAlias\\FixtureController');\n");
        $sandbox->write('vendor/autoload.php', '<?php require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire_once __DIR__.'/../src/Controller.php';\n");
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_route_alias', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\RouteAlias\\FixtureController::__invoke')", $kernel);
        self::assertStringContainsString('RouteAlias\FixtureController::__invoke', $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('a class alias of Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController', $run->findingsOf('routes'));
        self::assertStringContainsString('so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteServedThroughANumericClassAliasIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/CasedController.php', self::CASING_CONTROLLER."class_alias(FixtureController::class, '123');\n");
        $routes = ['dashboard_route_alias' => ['path' => '/alias', 'defaults' => ['_controller' => '123::__invoke']]];
        $sandbox->write('bin/console', $this->consoleListing('CasedController.php', $routes));

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_route_alias" is served by 123, a class alias of Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController', $run->findingsOf('routes'));
        self::assertStringContainsString('so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteServedThroughAnIntaktAliasOfAClassDeclaredOutsideIntaktFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/OutsideController.php', "<?php\nnamespace Fixture\\Outside;\nfinal class FixtureController\n{\n    public function __invoke(): void\n    {\n    }\n}\nclass_alias(FixtureController::class, 'Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\FixtureController');\n");
        $routes = ['dashboard_play_demo' => ['path' => '/demo', 'defaults' => ['_controller' => 'Intakt\Core\Dashboard\UseCase\PlayDemo\FixtureController::__invoke']]];
        $sandbox->write('bin/console', $this->consoleListing('OutsideController.php', $routes));

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_play_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\FixtureController, a class alias of Fixture\Outside\FixtureController', $run->findingsOf('routes'));
    }

    public function testAControllerSpelledInAnotherCaseBeforeItsDeclaredSpellingIsLoadedStillResolves(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/CasedController.php', self::CASING_CONTROLLER);
        $declared = 'Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController';
        $routes = [
            'lowercase_first' => ['path' => '/lower', 'defaults' => ['_controller' => strtolower($declared).'::__invoke']],
            'declared_second' => ['path' => '/declared', 'defaults' => ['_controller' => $declared.'::__invoke']],
        ];
        $sandbox->write('bin/console', "<?php\nspl_autoload_register(static function (string \$class): void {\n    if (".var_export($declared, true)." === \$class) {\n        require __DIR__.'/CasedController.php';\n    }\n});\necho in_array('debug:router', \$argv, true) ? ".var_export(json_encode($routes, JSON_THROW_ON_ERROR), true)." : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringNotContainsString('which is no declared class', $run->findingsOf('routes'));
        self::assertStringContainsString('Route "lowercase_first" is served by '.$declared.', so it must be named "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testATreeWhoseClassesCannotBeReflectedFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\nspl_autoload_register(static fn (string \$class) => throw new RuntimeException('autoload refused'));\necho in_array('debug:router', \$argv, true) ? '{\"dashboard_show_demo\":{\"path\":\"/demo\",\"defaults\":{\"_controller\":\"Intakt\\\\\\\\Core\\\\\\\\Dashboard\\\\\\\\UseCase\\\\\\\\PlayDemo\\\\\\\\PlayDemoController\"}}}' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('could not be reflected', $run->findingsOf('routes'));
    }

    public function testAConsoleThatPrintsNoServiceListFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\necho in_array('debug:router', \$argv, true) ? '{}' : 'no services';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('debug:container printed no service list in JSON', $run->findingsOf('routes'));
    }

    public function testARouteRenamedAfterAnEarlierRunIsReadFromTheChangedKernel(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Kernel.php', $this->kernelNamingTheRouteInItsContainer("'dashboard_play_demo'"));
        $warmed = $sandbox->check('--only=routes');
        self::assertTrue($warmed->passed('routes'), $warmed->output());
        $sandbox->write('src/Kernel.php', $this->kernelNamingTheRouteInItsContainer(self::MISNAMED));

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteListedWithoutItsDefaultsFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\necho '{\"dashboard_wrong\":{\"path\":\"/probe\",\"defaults\":null}}';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('debug:router printed no route list in JSON', $run->findingsOf('routes'));
    }

    public function testAConsoleThatCannotListTheRoutesFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Kernel.php', "<?php\nthrow new RuntimeException('broken kernel');\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('debug:router exited with 255', $run->findingsOf('routes'));
    }

    public function testAConsoleThatPrintsNoRouteListFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\necho '[\"not a route\"]';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('debug:router printed no route list in JSON', $run->findingsOf('routes'));
    }

    public function testATreeWithoutAConsoleFailsTheGate(): void
    {
        $run = $this->emptySandbox()->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('bin/console not found', $run->findingsOf('routes'));
    }

    /**
     * @param array<string, array{path: string, defaults: array<string, string>}> $routes
     */
    private function consoleListing(string $controllerFile, array $routes): string
    {
        return "<?php\nrequire __DIR__.'/".$controllerFile."';\necho in_array('debug:router', \$argv, true) ? ".var_export(json_encode($routes, JSON_THROW_ON_ERROR), true)." : '{\"definitions\":{},\"aliases\":{}}';\n";
    }

    // Because a route name taken from the compiled container stays in a warmed cache, where one written in configureRoutes is read again on every listing.
    private function kernelNamingTheRouteInItsContainer(string $name): string
    {
        $kernel = (string) file_get_contents(__DIR__.'/Fixtures/'.self::FIXTURE.'/src/Kernel.php.fixture');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->parameters()->set('fixture.route_name', ".$name.');', $kernel);

        return str_replace("\$routes->add('dashboard_show_demo'", "\$routes->add(\$this->getContainer()->getParameter('fixture.route_name')", $kernel);
    }

    private function kernelSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith(self::FIXTURE);
        // Because the fixture boots a real kernel, it borrows this repository's installed Symfony instead of shipping its own.
        $sandbox->write('vendor/autoload.php', '<?php return require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\n");

        return $sandbox;
    }
}
