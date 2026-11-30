<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\RouteNamesGate;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(RouteNamesGate::class)]
#[UsesClass(BootedConsole::class)]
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

    public function testARouteWhoseControllerIsANumericServiceIdFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_show_demo":{"path":"/demo","defaults":{"_controller":"123::__invoke"}}}'
                : '{"definitions":{"123":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseControllerIsANumericServiceAliasFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_show_demo":{"path":"/demo","defaults":{"_controller":["456","__invoke"]}}}'
                : '{"definitions":{"123":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{"456":{"service":"123","public":true}}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteWhoseServiceClassCannotBeLoadedFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $kernel = str_replace("'http_method_override' => false]);", "'http_method_override' => false]);\n        \$container->services()->set('dashboard.gone', 'Intakt\\Core\\Dashboard\\UseCase\\Gone\\GoneController')->public();", $kernel);
        $served = str_replace("'dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController')", "'dashboard_gone', '/demo')->controller('dashboard.gone::__invoke')", $kernel);
        self::assertStringContainsString("controller('dashboard.gone::__invoke')", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_gone" is served by dashboard.gone, which names no service or class the booted console can load', $run->findingsOf('routes'));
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
        self::assertStringContainsString('Route "dashboard_route_alias" is served by Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController, an alias of the class Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController', $run->findingsOf('routes'));
        self::assertStringContainsString('name the route "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteServedThroughANumericClassAliasIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            eval('namespace Intakt\Core\Dashboard\UseCase\RouteCasing; final class FixtureController { public function __invoke() {} }');
            class_alias('Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController', '123');
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_route_alias":{"path":"/demo","defaults":{"_controller":"123::__invoke"}}}'
                : '{"definitions":{},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_route_alias" is served by 123, an alias of the class Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController', $run->findingsOf('routes'));
        self::assertStringContainsString('name the route "dashboard_route_casing"', $run->findingsOf('routes'));
    }

    public function testARouteServedThroughAnIntaktAliasOfAClassDeclaredOutsideIntaktFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            eval('namespace Outside\Probe; final class FixtureController { public function __invoke() {} }');
            class_alias('Outside\Probe\FixtureController', 'Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController');
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_route_casing":{"path":"/demo","defaults":{"_controller":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\RouteCasing\\\\FixtureController::__invoke"}}}'
                : '{"definitions":{},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_route_casing" is served by Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController, an alias of the class Outside\Probe\FixtureController', $run->findingsOf('routes'));
    }

    public function testARouteNamingAnOutsideClassWithTwoLeadingBackslashesFailsTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            eval('namespace Outside\Probe; final class FixtureController { public function __invoke() {} }');
            echo in_array('debug:router', $argv, true)
                ? json_encode(['legacy_profiler' => ['path' => '/demo', 'defaults' => ['_controller' => '\\\\Outside\Probe\FixtureController::__invoke']]])
                : '{"definitions":{},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('which names no service or class the booted console can load', $run->findingsOf('routes'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedClassEntries(): iterable
    {
        yield 'three names' => ['[["Alias","FixtureController","extra"]]'];
        yield 'an object with keys 0 and 1' => ['[{"0":"Alias","1":"FixtureController"}]'];
        yield 'a number as the declared name' => ['[["Alias",17]]'];
    }

    #[DataProvider('malformedClassEntries')]
    public function testAReflectionAnswerWhoseClassEntryIsNotAPairOfTwoNamesFailsTheGate(string $entries): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', sprintf(<<<'PHP'
            <?php
            final class FixtureController { public function __invoke() {} }
            // Because this shutdown function is registered after the gate's hook, it replaces the hook's answer.
            register_shutdown_function(static function (): void {
                $answer = dirname((string) ini_get('auto_prepend_file')).'/declared.json';
                if (is_file($answer)) {
                    file_put_contents($answer, '{"classes":%s,"functions":[]}');
                }
            });
            echo in_array('debug:router', $argv, true)
                ? '{"health":{"path":"/demo","defaults":{"_controller":"FixtureController::__invoke"}}}'
                : '{"definitions":{},"aliases":{}}';

            PHP, $entries));

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('could not be reflected', $run->findingsOf('routes'));
    }

    public function testARouteWhoseClassIsDeclaredWhileALaterRoutesClassLoadsIsNamedAfterTheDeclaredClass(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            spl_autoload_register(static function (string $name): void {
                if ('Intakt\Core\Dashboard\UseCase\RouteOther\Second' === $name) {
                    eval('namespace Intakt\Core\Dashboard\UseCase\RouteOther; final class Second { public function __invoke() {} }');
                    eval('namespace Intakt\Core\Dashboard\UseCase\RouteCasing; final class First { public function __invoke() {} }');
                }
            });
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_route_casing":{"path":"/first","defaults":{"_controller":"intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\RouteCasing\\\\First::__invoke"}},"dashboard_route_other":{"path":"/second","defaults":{"_controller":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\RouteOther\\\\Second::__invoke"}}}'
                : '{"definitions":{},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->passed('routes'), $run->output());
    }

    public function testARouteWhoseControllerIsADeclaredFunctionPassesTheGate(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\nfunction route_review_controller() {}\necho in_array('debug:router', \$argv, true) ? '{\"health\":{\"path\":\"/health\",\"defaults\":{\"_controller\":\"route_review_controller\"}}}' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->passed('routes'), $run->output());
    }

    public function testARouteServiceIsJudgedByItsClassEvenWhenLoadingAnEarlierRoutesClassDeclaresAFunctionOfItsId(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            spl_autoload_register(static function (string $name): void {
                if ('RouteProbeOtherController' === $name) {
                    eval('class RouteProbeOtherController { public function __invoke() {} } function route_probe_health() {}');
                }
            });
            echo in_array('debug:router', $argv, true)
                ? '{"external_earlier":{"path":"/other","defaults":{"_controller":"RouteProbeOtherController::__invoke"}},"dashboard_show_demo":{"path":"/demo","defaults":{"_controller":"route_probe_health"}}}'
                : '{"definitions":{"route_probe_health":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testARouteServiceIsJudgedByItsClassEvenWhenOnlyTheConsoleDeclaresAFunctionOfItsId(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            function console_route_helper() {}
            echo in_array('debug:router', $argv, true)
                ? '{"dashboard_show_demo":{"path":"/demo","defaults":{"_controller":"console_route_helper"}}}'
                : '{"definitions":{"console_route_helper":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo"', $run->findingsOf('routes'));
    }

    public function testAFactoryServiceWhoseConfiguredClassIsAnInterfaceFailsTheGateEvenWhenTheConsoleDeclaresAFunctionOfItsId(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', <<<'PHP'
            <?php
            require __DIR__.'/../vendor/autoload.php';
            function console_route_helper() {}
            echo in_array('debug:router', $argv, true)
                ? '{"health":{"path":"/health","defaults":{"_controller":"console_route_helper"}}}'
                : '{"definitions":{"console_route_helper":{"class":"Psr\\\\Container\\\\ContainerInterface"}},"aliases":{}}';

            PHP);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "health" is served by console_route_helper, which names no service or class the booted console can load', $run->findingsOf('routes'));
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

    public function testAConsoleThatPrintsNoJsonFailsTheGateWithItsErrorLine(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\nfwrite(STDERR, \"boom: kernel broke\\n\");\necho 'not json';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('debug:router printed no route list in JSON, so the routes cannot be read: boom: kernel broke', $run->findingsOf('routes'));
    }

    public function testARouteWithANumericNameIsJudgedByTheNamingRule(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('src/Controller.php', "<?php\nnamespace Intakt\\Core\\Dashboard\\UseCase\\ShowBoard;\nuse Symfony\\Component\\Routing\\Attribute\\Route;\n#[Route('/board', name: '123')]\nfinal class ShowBoardController\n{\n    public function __invoke(): \\Symfony\\Component\\HttpFoundation\\Response\n    {\n        return new \\Symfony\\Component\\HttpFoundation\\Response('board');\n    }\n}\n");
        $sandbox->write('vendor/autoload.php', '<?php $loader = require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire_once __DIR__.'/../src/Controller.php';\nreturn \$loader;\n");
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("\$routes->add('dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController');", "\$routes->import(__DIR__.'/Controller.php', 'attribute');", $kernel);
        self::assertStringContainsString("'attribute'", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "123" is served by Intakt\Core\Dashboard\UseCase\ShowBoard\ShowBoardController, so it must be named "dashboard_show_board"', $run->findingsOf('routes'));
    }

    #[TestWith(['0'])]
    #[TestWith(['123'])]
    public function testABootedRouterReportsItsNumericRouteName(string $name): void
    {
        $sandbox = $this->kernelSandbox();
        $kernel = (string) file_get_contents($sandbox->root.'/src/Kernel.php');
        $served = str_replace("\$routes->add('dashboard_show_demo', '/demo')->controller('Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController');", "\$routes->add('".$name."', '/demo')->controller('strlen');", $kernel);
        self::assertStringContainsString("'strlen'", $served);
        $sandbox->write('src/Kernel.php', $served);

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "'.$name.'" has a numeric name', $run->findingsOf('routes'));
    }

    public function testARouteListPrintedAsAJsonListFailsWithTheNumericNameFinding(): void
    {
        $sandbox = $this->kernelSandbox();
        $sandbox->write('bin/console', "<?php\necho in_array('debug:router', \$argv, true) ? '[{\"path\":\"/redirect\",\"defaults\":{}}]' : '{\"definitions\":{},\"aliases\":{}}';\n");

        $run = $sandbox->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('Route "0" has a numeric name', $run->findingsOf('routes'));
    }

    public function testATreeWithoutAConsoleFailsTheGate(): void
    {
        $run = $this->emptySandbox()->check('--only=routes');

        self::assertTrue($run->failed('routes'), $run->output());
        self::assertStringContainsString('bin/console not found', $run->findingsOf('routes'));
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
