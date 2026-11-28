<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController;
use Intakt\Gates\AttributeRegistrationGate;
use Intakt\Gates\Registration\ApplicationClass;
use Intakt\Gates\Registration\Assignments;
use Intakt\Gates\Registration\CallableCalls;
use Intakt\Gates\Registration\ClosureArgument;
use Intakt\Gates\Registration\ClosureArguments;
use Intakt\Gates\Registration\ConfigFile;
use Intakt\Gates\Registration\ConfigFiles;
use Intakt\Gates\Registration\ConfigImport;
use Intakt\Gates\Registration\ConfigTree;
use Intakt\Gates\Registration\PhpCommands;
use Intakt\Gates\Registration\PhpDefaults;
use Intakt\Gates\Registration\PhpImports;
use Intakt\Gates\Registration\PhpNodes;
use Intakt\Gates\Registration\PhpRegistrations;
use Intakt\Gates\Registration\PhpRoutes;
use Intakt\Gates\Registration\PhpServiceClasses;
use Intakt\Gates\Registration\ServiceClasses;
use Intakt\Gates\Registration\YamlRegistrations;
use Intakt\Gates\Registration\YamlRoutes;
use Intakt\Gates\Registration\YamlSections;
use Intakt\Gates\Registration\YamlServiceImports;
use Intakt\Gates\Registration\YamlServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(AttributeRegistrationGate::class)]
#[CoversClass(ApplicationClass::class)]
#[CoversClass(YamlRegistrations::class)]
#[CoversClass(PhpRegistrations::class)]
#[CoversClass(ServiceClasses::class)]
#[CoversClass(ConfigImport::class)]
#[CoversClass(ConfigFile::class)]
#[CoversClass(ConfigFiles::class)]
#[CoversClass(YamlRoutes::class)]
#[CoversClass(YamlServices::class)]
#[CoversClass(PhpNodes::class)]
#[CoversClass(PhpRoutes::class)]
#[CoversClass(PhpCommands::class)]
#[CoversClass(PhpServiceClasses::class)]
#[CoversClass(Assignments::class)]
#[CoversClass(CallableCalls::class)]
#[CoversClass(PhpImports::class)]
#[CoversClass(PhpDefaults::class)]
#[CoversClass(ConfigTree::class)]
#[CoversClass(ClosureArgument::class)]
#[CoversClass(ClosureArguments::class)]
#[CoversClass(YamlSections::class)]
#[CoversClass(YamlServiceImports::class)]
final class AttributeRegistrationGateTest extends SandboxTestCase
{
    private const string CONTROLLER = PlayDemoController::class;
    private const string COMMAND = 'Intakt\Core\Ai\UseCase\ListProjects\ListProjectsCommand';
    private const string ROUTE_RULE = 'in config; declare the route with #[Route] on the controller instead (rule: routes use Symfony\'s attributes)';
    private const string COMMAND_RULE = 'declare the command with #[AsCommand] on its class instead (rule: commands use Symfony\'s attributes)';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function registrationsInConfig(): iterable
    {
        yield 'YAML route naming a controller class' => ['config/routes.yaml', "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n", 'config/routes.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML route naming a controller method in another letter case' => ['config/routes.yaml', "demo:\n    path: /demo\n    controller: 'INTAKT\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController::__invoke'\n", 'route "demo" registers INTAKT\Core\Dashboard\UseCase\PlayDemo\PlayDemoController::__invoke '.self::ROUTE_RULE];
        yield 'YAML route of one environment naming a [class, method] default' => ['config/routes/dev.yaml', "when@dev:\n    demo:\n        path: /demo\n        defaults:\n            _controller: ['".self::CONTROLLER."', '__invoke']\n", 'config/routes/dev.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML service tagged by name' => ['config/services.yaml', "services:\n    ".self::COMMAND.":\n        tags: [console.command]\n", 'config/services.yaml: service "'.self::COMMAND.'" registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'YAML service of one environment with a class and a tag map' => ['config/packages/commands.yaml', "when@prod:\n    services:\n        app.list:\n            class: ".self::COMMAND."\n            tags:\n                - { name: console.command, command: 'intakt:list' }\n", 'config/packages/commands.yaml: service "app.list" registers '.self::COMMAND.' as a console command'];
        yield 'YAML service with a tag keyed by its name' => ['config/services.yaml', "services:\n    ".self::COMMAND.":\n        tags:\n            - console.command: { command: 'intakt:list' }\n", 'service "'.self::COMMAND.'" registers '.self::COMMAND.' as a console command'];
        yield 'YAML prototype tagging every class' => ['config/services.yaml', "services:\n    Intakt\\:\n        resource: '../src/'\n        tags: [console.command]\n", 'service "Intakt\" registers Intakt\ as a console command'];
        yield 'YAML defaults tagging an application service of the file' => ['config/services.yaml', "services:\n    _defaults:\n        tags: [console.command]\n    vendor.command:\n        class: Vendor\\Tool\\ToolCommand\n    ".self::COMMAND.": ~\n", 'config/services.yaml: service "'.self::COMMAND.'" registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'YAML instanceof tagging an application interface' => ['config/services.yaml', "services:\n    _instanceof:\n        Intakt\\Core\\Platform\\Contract\\Command:\n            tags: [console.command]\n", 'config/services.yaml: _instanceof Intakt\Core\Platform\Contract\Command tags its services "console.command"; '.self::COMMAND_RULE];
        yield 'PHP route naming an aliased controller class' => ['config/routes/demo.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\RoutingConfigurator;\nuse ".self::CONTROLLER." as Demo;\nreturn static function (RoutingConfigurator \$routes): void {\n    \$routes->add('demo', '/demo')->controller(Demo::class);\n};\n", 'config/routes/demo.php:5: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route naming a [class, method] default' => ['config/routes/demo.php', "<?php\nuse Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\{PlayDemoController};\nreturn static function (\$routes): void {\n    \$routes->add('demo', '/demo')->defaults(['_controller' => [PlayDemoController::class, '__invoke']]);\n};\n", 'config/routes/demo.php:4: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route naming the controller by a named argument' => ['config/routes/demo.php', "<?php\nreturn static function (\$routes): void {\n    \$routes?->add('demo', '/demo')?->controller(controller: '".self::CONTROLLER."::__invoke');\n};\n", 'config/routes/demo.php:3: route registers '.self::CONTROLLER.'::__invoke '.self::ROUTE_RULE];
        yield 'PHP service tagged after a group import' => ['config/packages/commands.php', "<?php\nuse Intakt\\Core\\Ai\\UseCase\\ListProjects\\{ListProjectsCommand, ListProjectsQuery};\nreturn static function (\$container): void {\n    \$container->services()\n        ->set(ListProjectsCommand::class)\n        ->autowire()\n        ->tag('console.command', ['command' => 'intakt:list']);\n};\n", 'config/packages/commands.php:4: service registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'PHP service tagged by a named argument through a nullsafe call' => ['config/packages/commands.php', "<?php\nnamespace Intakt\\Core\\Ai\\UseCase\\ListProjects;\nreturn static function (\$services): void {\n    \$services?->set('app.list', ListProjectsCommand::class)?->tag(name: 'console.command');\n};\n", 'config/packages/commands.php:4: service registers '.self::COMMAND.' as a console command'];
        yield 'PHP service assigned to a variable and tagged afterwards' => ['config/services.php', "<?php\nuse ".self::COMMAND.";\nreturn static function (\$container): void {\n    \$command = \$container->services()->set(ListProjectsCommand::class);\n    \$command->autowire();\n    \$command->tag('console.command');\n};\n", 'config/services.php:6: service registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'PHP instanceof tagging an application interface' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$services->instanceof('Intakt\\Core\\Platform\\Contract\\Command')->tag('console.command');\n};\n", 'config/services.php:3: service registers Intakt\Core\Platform\Contract\Command as a console command'];
        yield 'PHP prototype tagging every class' => ['config/packages/commands.php', "<?php\nreturn static function (\$services): void {\n    \$services->load('Intakt\\\\', '../src/')->tag('console.command');\n};\n", 'service registers Intakt\ as a console command'];
        yield 'PHP array config tagging a service' => ['config/packages/commands.php', "<?php\nuse ".self::COMMAND.";\nreturn ['services' => [\n    ListProjectsCommand::class => ['tags' => [['name' => 'console.command']]],\n]];\n", 'config/packages/commands.php:4: service registers '.self::COMMAND.' as a console command'];
        yield 'PHP array config with a class and a tag keyed by its name' => ['config/packages/commands.php', "<?php\nreturn ['services' => [\n    'app.list' => ['class' => '".self::COMMAND."', 'tags' => [['console.command' => ['command' => 'intakt:list']]]],\n]];\n", 'service registers '.self::COMMAND.' as a console command'];
        yield 'PHP array config route' => ['config/routes/demo.php', "<?php\nreturn ['demo' => ['path' => '/demo', 'controller' => '".self::CONTROLLER."']];\n", 'config/routes/demo.php:2: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML route of every environment sharing its name with a vendor route of one environment' => ['config/routes.yaml', "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\nwhen@test:\n    demo:\n        path: /test-demo\n        controller: Vendor\\Demo\n", 'config/routes.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP defaults tagging an application service of the file' => ['config/services.php', "<?php\nreturn static function (\$container): void {\n    \$services = \$container->services();\n    \$services->defaults()->tag('console.command');\n    \$services->set('Vendor\\Tool\\ToolCommand');\n    \$services->set('".self::COMMAND."');\n};\n", 'config/services.php:6: service registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'PHP service whose class is given through class()' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$services->set('app.list')->class('".self::COMMAND."')->tag('console.command');\n};\n", 'config/services.php:3: service registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'PHP route configuring its controller through a first-class callable it calls' => ['config/routes/demo.php', "<?php\nuse ".self::CONTROLLER.";\nreturn static function (\$routes): void {\n    \$configureController = \$routes->add('demo', '/demo')->controller(...);\n    \$configureController(PlayDemoController::class);\n};\n", 'config/routes/demo.php:5: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route handing its controller callable to other code' => ['config/routes/demo.php', "<?php\nreturn static function (\$routes): void {\n    array_map(\$routes->add('demo', '/demo')->controller(...), ['Vendor\\Demo']);\n};\n", 'config/routes/demo.php:3: hands ->controller(...) on as a callable, so the gate cannot read what it registers; call ->controller() directly'];
        yield 'PHP array route of one environment returned through Routes::config()' => ['config/routes/demo.php', "<?php\nuse Symfony\\Component\\Routing\\Loader\\Configurator\\Routes;\nreturn Routes::config(['when@dev' => ['demo' => ['path' => '/demo', 'controller' => '".self::CONTROLLER."']]]);\n", 'config/routes/demo.php:3: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP service reassigned through a fluent call before its tag' => ['config/services.php', "<?php\nuse ".self::COMMAND.";\nreturn static function (\$container): void {\n    \$command = \$container->services()->set(ListProjectsCommand::class);\n    \$command = \$command->autowire();\n    \$command->tag('console.command', ['command' => 'intakt:list']);\n};\n", 'config/services.php:6: service registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE];
        yield 'PHP service whose class is held in a variable' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$class = '".self::COMMAND."';\n    \$services->set(\$class)->tag('console.command');\n};\n", 'config/services.php:4: service registers '.self::COMMAND.' as a console command'];
        yield 'PHP route naming its controller through a local variable' => ['config/routes/demo.php', "<?php\nuse ".self::CONTROLLER.";\nreturn static function (\$routes): void {\n    \$controller = PlayDemoController::class;\n    \$routes->add('demo', '/demo')->controller(\$controller);\n};\n", 'config/routes/demo.php:5: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route naming its default controller through local variables' => ['config/routes/demo.php', "<?php\nreturn static function (\$routes): void {\n    \$controller = '".self::CONTROLLER."';\n    \$defaults = ['_controller' => \$controller];\n    \$routes->add('demo', '/demo')->defaults(\$defaults);\n};\n", 'config/routes/demo.php:5: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route handing its controller callable to a local closure that calls it' => ['config/routes/demo.php', "<?php\nreturn static function (\$routes): void {\n    \$configure = static fn (callable \$controller) => \$controller('".self::CONTROLLER."');\n    \$configure(\$routes->add('demo', '/demo')->controller(...));\n};\n", 'config/routes/demo.php:3: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route handing its controller callable to a local closure that hands it on' => ['config/routes/demo.php', "<?php\nreturn static function (\$routes): void {\n    \$configure = static fn (callable \$controller) => array_map(\$controller, ['Vendor\\Demo']);\n    \$configure(\$routes->add('demo', '/demo')->controller(...));\n};\n", 'config/routes/demo.php:4: hands ->controller(...) on as a callable'];
        yield 'kernel configuring a route' => ['src/Kernel.php', "<?php\nnamespace Intakt;\nuse Intakt\\Core\\Dashboard\\UseCase\\PlayDemo\\PlayDemoController;\nfinal class Kernel\n{\n    protected function configureRoutes(\$routes): void\n    {\n        \$routes->add('demo', '/demo')->controller(PlayDemoController::class);\n    }\n}\n", 'src/Kernel.php:8: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
    }

    #[DataProvider('registrationsInConfig')]
    public function testARouteOrCommandOfAnApplicationClassRegisteredInConfigFailsTheGate(string $file, string $contents, string $finding): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write($file, $contents);

        $run = $sandbox->check('--only=registration');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedConfig(): iterable
    {
        yield 'attribute route loaders' => ['config/routes.yaml', "controllers:\n    resource: routing.controllers\nmcp:\n    resource: .\n    type: mcp\nattributes:\n    resource: ../src/Core/\n    type: attribute\n"];
        yield 'a vendor controller route of one environment' => ['config/routes/framework.yaml', "when@dev:\n    _errors:\n        resource: '@FrameworkBundle/Resources/config/routing/errors.php'\n    redirect:\n        path: /old\n        controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController\n"];
        yield 'a vendor service tagged as a command' => ['config/services.yaml', "services:\n    vendor.command:\n        class: Vendor\\Tool\\ToolCommand\n        tags: [console.command]\n"];
        yield 'an application service with another tag' => ['config/services.yaml', "services:\n    ".self::COMMAND.":\n        tags: [kernel.reset, { name: monolog.logger }]\n"];
        yield 'an application command defined without a tag' => ['config/packages/ai.php', "<?php\nuse ".self::COMMAND.";\nreturn static function (\$container): void {\n    \$container->services()->set(ListProjectsCommand::class)->autowire()->autoconfigure()->tag('kernel.reset');\n};\n"];
        yield 'a vendor route in PHP' => ['config/routes/vendor.php', "<?php\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController;\nreturn static function (\$routes): void {\n    \$routes->add('old', '/old')->controller(RedirectController::class);\n};\n"];
        yield 'a vendor command given an application class as an argument' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$services->set('vendor.command', 'Vendor\\Tool\\ToolCommand')->args(['".self::COMMAND."'])->tag('console.command');\n};\n"];
        yield 'a vendor command assigned to a variable that later names another service' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$command = \$services->set('vendor.command', 'Vendor\\Tool\\ToolCommand');\n    \$command->tag('console.command');\n    \$command = \$services->set('".self::COMMAND."');\n};\n"];
        yield 'YAML defaults tagging only vendor services' => ['config/services.yaml', "services:\n    _defaults:\n        tags: [console.command]\n    vendor.command:\n        class: Vendor\\Tool\\ToolCommand\n    app.alias: '@vendor.command'\n"];
        yield 'controller keys of arrays that are no route' => ['config/packages/framework.php', "<?php\nreturn ['framework' => ['x' => ['controller' => '".self::CONTROLLER."']], 'parameters' => ['controller' => '".self::CONTROLLER."', '_controller' => '".self::CONTROLLER."']];\n"];
        yield 'a route configuring its controller through a first-class callable' => ['config/routes/vendor.php', "<?php\nuse Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController;\nreturn static function (\$routes): void {\n    \$configureController = \$routes->add('redirect', '/old')->controller(...);\n    \$configureController(RedirectController::class);\n};\n"];
        yield 'constant tags naming classes that do not exist' => ['config/services.yaml', "parameters:\n    !php/const Intakt\\Missing\\Services::ID: 1\n    limit: !php/const Intakt\\Missing\\Services::LIMIT\n    modes: [!php/enum Intakt\\Missing\\Mode::Fast, !php/enum Intakt\\Missing\\Mode::Slow->value]\nservices:\n    vendor.tool: { class: Vendor\\Tool\\Tool, arguments: [!php/const PHP_EOL] }\n"];
        yield 'constant tag text inside quoted strings' => ['config/services.yaml', "parameters:\n    example: '!php/const Intakt\\Demo::ID'\n    note: 'see !php/const Foo::BAR here'\n    quoted: \"!php/enum Intakt\\\\Mode::Fast\"\n"];
        yield 'constant tag text after a colon or a comma inside quoted strings' => ['config/services.yaml', "parameters:\n    example: 'Use: !php/const PHP_EOL'\n    note: 'a, !php/const Foo::BAR'\n    double: \"x: !php/enum Intakt\\\\Mode::Fast\"\n    list: ['a, !php/const Foo::BAR', \"b: !php/const PHP_EOL\"]\n    !php/const Intakt\\Missing\\Services::ID: 'it''s: !php/const PHP_EOL'\n"];
        yield 'PHP defaults tagging commands only after the application services' => ['config/services.php', "<?php\nuse ".self::CONTROLLER.";\nuse Symfony\\Component\\Messenger\\Command\\ConsumeMessagesCommand;\nreturn static function (\$container): void {\n    \$services = \$container->services();\n    \$services->set(PlayDemoController::class);\n    \$services->defaults()->tag('console.command');\n    \$services->set(ConsumeMessagesCommand::class);\n};\n"];
        yield 'PHP defaults tagging commands replaced before an application service' => ['config/services.php', "<?php\nreturn static function (\$services): void {\n    \$services->defaults()->tag('console.command');\n    \$services->set('Vendor\\Tool\\ToolCommand');\n    \$services->defaults()->autowire();\n    \$services->set('".self::COMMAND."');\n};\n"];
        yield 'a route handing its controller callable to a local closure that calls it with a vendor controller' => ['config/routes/vendor.php', "<?php\nreturn static function (\$routes): void {\n    \$configure = static fn (callable \$controller) => \$controller('Vendor\\Demo');\n    \$configure(\$routes->add('demo', '/demo')->controller(...));\n};\n"];
        yield 'a route handing its controller callable through a variable to a local closure' => ['config/routes/vendor.php', "<?php\nreturn static function (\$routes): void {\n    \$configureController = \$routes->add('demo', '/demo')->controller(...);\n    (static function (callable \$controller): void { \$controller('Vendor\\Demo'); })(\$configureController);\n};\n"];
        yield 'a parameter holding path and controller keys' => ['config/services.php', "<?php\nreturn static function (\$container): void {\n    \$container->parameters()->set('demo.metadata', ['path' => '/demo', 'controller' => '".self::CONTROLLER."']);\n};\n"];
        yield 'a returned array in a route file that holds no route' => ['config/routes/demo.php', "<?php\n\$metadata = ['demo' => ['path' => '/demo', 'controller' => '".self::CONTROLLER."']];\nreturn [];\n"];
        yield 'the gates own configuration' => ['config/gates/routes.yaml', "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n"];
        yield 'a route outside config' => ['tests/routes.yaml', "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n"];
    }

    #[DataProvider('allowedConfig')]
    public function testConfigThatRegistersNoApplicationRouteOrCommandPassesTheGate(string $file, string $contents): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write($file, $contents);

        $run = $sandbox->check('--only=registration');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('registration'), $run->output());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function routesReachingAnApplicationController(): iterable
    {
        $route = "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n";

        yield 'YAML route naming the service ID of a controller' => [['config/routes.yaml' => "demo:\n    path: /demo\n    controller: app.demo::__invoke\n", 'config/services.yaml' => "services:\n    app.demo:\n        class: ".self::CONTROLLER."\n        public: true\n"], 'config/routes.yaml: route "demo" registers app.demo::__invoke (service of '.self::CONTROLLER.') '.self::ROUTE_RULE];
        yield 'YAML route naming an alias of a controller service' => [['config/routes/demo.yaml' => "demo:\n    path: /demo\n    controller: app.demo\n", 'config/services.yaml' => "services:\n    app.demo: '@app.real'\n    app.real:\n        alias: ".self::CONTROLLER."\n"], 'config/routes/demo.yaml: route "demo" registers app.demo (service of '.self::CONTROLLER.') '.self::ROUTE_RULE];
        yield 'PHP route naming a service defined in PHP' => [['config/routes/demo.php' => "<?php\nreturn static function (\$routes): void {\n    \$routes->add('demo', '/demo')->controller('app.demo::__invoke');\n};\n", 'config/services.php' => "<?php\nuse ".self::CONTROLLER.";\nreturn static function (\$services): void {\n    \$services->set('app.demo', PlayDemoController::class)->public();\n};\n"], 'config/routes/demo.php:3: route registers app.demo::__invoke (service of '.self::CONTROLLER.') '.self::ROUTE_RULE];
        yield 'YAML route file outside config/routes imported by the route file' => [['config/routes.yaml' => "custom:\n    resource: extra.yaml\n", 'config/extra.yaml' => $route], 'config/extra.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML route file outside config imported through a glob of one environment' => [['config/routes/extra.yaml' => "when@dev:\n    extra:\n        resource: '../../routing/{dev,test}/*.yaml'\n        type: glob\n", 'routing/dev/demo.yaml' => $route], 'routing/dev/demo.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML route file imported through a glob with a character range' => [['config/routes/extra.yaml' => "extra:\n    resource: '../../routing/d[0-9].yaml'\n    type: glob\n", 'routing/d5.yaml' => $route], 'routing/d5.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'PHP route naming a service whose class is given through class()' => [['config/routes/demo.php' => "<?php\nreturn static function (\$routes): void {\n    \$routes->add('demo', '/demo')->controller('app.demo');\n};\n", 'config/services.php' => "<?php\nreturn static function (\$services): void {\n    \$services->set('app.demo')->class('".self::CONTROLLER."')->public();\n};\n"], 'config/routes/demo.php:3: route registers app.demo (service of '.self::CONTROLLER.') '.self::ROUTE_RULE];
        yield 'PHP route file imported by a YAML route file' => [['config/routes.yaml' => "custom:\n    resource: ../routing/demo.php\n", 'routing/demo.php' => "<?php\nreturn static function (\$routes): void {\n    \$routes->add('demo', '/demo')->controller('".self::CONTROLLER."');\n};\n"], 'routing/demo.php:3: route registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
        yield 'YAML route file imported by the kernel' => [['src/Kernel.php' => "<?php\nnamespace Intakt;\nfinal class Kernel\n{\n    protected function configureRoutes(\$routes): void\n    {\n        \$routes->import('../routing/demo.yaml');\n    }\n}\n", 'routing/demo.yaml' => $route], 'routing/demo.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('routesReachingAnApplicationController')]
    public function testARouteReachingAnApplicationControllerThroughAServiceOrAnImportFailsTheGate(array $files, string $finding): void
    {
        $sandbox = $this->emptySandbox();

        foreach ($files as $file => $contents) {
            $sandbox->write($file, $contents);
        }

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function routesReachingNoApplicationController(): iterable
    {
        $route = "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n";

        yield 'YAML route naming the service ID of a vendor controller' => [['config/routes.yaml' => "old:\n    path: /old\n    controller: app.redirect\n", 'config/services.yaml' => "services:\n    app.redirect:\n        class: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController\n"]];
        yield 'a route file nothing imports' => [['config/routes.yaml' => "controllers:\n    resource: routing.controllers\n", 'routing/demo.yaml' => $route]];
        yield 'an attribute import of a controller file' => [['config/routes.yaml' => "demo:\n    resource: ../src/Demo.yaml\n    type: attribute\n", 'src/Demo.yaml' => $route]];
        yield 'a service import of the kernel outside configureRoutes' => [['src/Kernel.php' => "<?php\nnamespace Intakt;\nfinal class Kernel\n{\n    protected function configureContainer(\$container): void\n    {\n        \$container->import('../routing/demo.yaml');\n    }\n}\n", 'routing/demo.yaml' => $route]];
        yield 'an import climbing out of the repository' => [['config/routes.yaml' => "outside:\n    resource: ../../../routing/demo.yaml\n", 'routing/demo.yaml' => $route]];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('routesReachingNoApplicationController')]
    public function testARouteThatReachesNoApplicationControllerPassesTheGate(array $files): void
    {
        $sandbox = $this->emptySandbox();

        foreach ($files as $file => $contents) {
            $sandbox->write($file, $contents);
        }

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function commandsInImportedServiceFiles(): iterable
    {
        $commands = "services:\n    ".self::COMMAND.":\n        tags: [console.command]\n";
        $finding = 'app/commands.yaml: service "'.self::COMMAND.'" registers '.self::COMMAND.' as a console command in config; '.self::COMMAND_RULE;

        yield 'YAML service file outside config imported by a resource map' => [['config/services.yaml' => "imports:\n    - { resource: ../app/commands.yaml }\n", 'app/commands.yaml' => $commands], $finding];
        yield 'YAML service file imported by a string of one environment' => [['config/services.yaml' => "when@prod:\n    imports:\n        - ../app/commands.yaml\n", 'app/commands.yaml' => $commands], $finding];
        yield 'YAML service file imported by a PHP service file' => [['config/services.php' => "<?php\nreturn static function (\$container): void {\n    \$container->import('../app/commands.yaml');\n};\n", 'app/commands.yaml' => $commands], $finding];
        yield 'YAML service file imported by the kernel' => [['src/Kernel.php' => "<?php\nnamespace Intakt;\nfinal class Kernel\n{\n    protected function configureContainer(\$container): void\n    {\n        \$container->import('../app/commands.yaml');\n    }\n}\n", 'app/commands.yaml' => $commands], $finding];
        yield 'PHP service file imported through a glob by an imported service file' => [['config/services.yaml' => "imports:\n    - { resource: '../app/*.yaml' }\n", 'app/more.yaml' => "imports:\n    - more/commands.php\n", 'app/more/commands.php' => "<?php\nreturn static function (\$services): void {\n    \$services->set('".self::COMMAND."')->tag('console.command');\n};\n"], 'app/more/commands.php:3: service registers '.self::COMMAND.' as a console command'];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('commandsInImportedServiceFiles')]
    public function testACommandInAServiceFileThatConfigImportsFailsTheGate(array $files, string $finding): void
    {
        $sandbox = $this->emptySandbox();

        foreach ($files as $file => $contents) {
            $sandbox->write($file, $contents);
        }

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString($finding, $run->findingsOf('registration'));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function serviceFilesRegisteringNoApplicationCommand(): iterable
    {
        $commands = "services:\n    ".self::COMMAND.":\n        tags: [console.command]\n";

        yield 'a service file nothing imports' => [['config/services.yaml' => "services: ~\n", 'app/commands.yaml' => $commands]];
        yield 'a service import climbing out of the repository' => [['config/services.yaml' => "imports:\n    - ../../../app/commands.yaml\n", 'app/commands.yaml' => $commands]];
        yield 'a vendor command in an imported service file' => [['config/services.yaml' => "imports:\n    - ../app/commands.yaml\n", 'app/commands.yaml' => "services:\n    vendor.command:\n        class: Vendor\\Tool\\ToolCommand\n        tags: [console.command]\n"]];
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('serviceFilesRegisteringNoApplicationCommand')]
    public function testAServiceFileThatRegistersNoApplicationCommandForTheConfigPassesTheGate(array $files): void
    {
        $sandbox = $this->emptySandbox();

        foreach ($files as $file => $contents) {
            $sandbox->write($file, $contents);
        }

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAnImportedServiceFileThatIsNoValidYamlFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/services.yaml', "imports:\n    - ../app/commands.yaml\n");
        $sandbox->write('app/commands.yaml', "services: [unclosed\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('app/commands.yaml: not valid YAML, so the routes and commands it registers cannot be read', $run->findingsOf('registration'));
    }

    public function testAnImportedRouteFileThatIsNoValidYamlFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/routes.yaml', "custom:\n    resource: ../routing/demo.yaml\n");
        $sandbox->write('routing/demo.yaml', "demo: [unclosed\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('routing/demo.yaml: not valid YAML, so the routes and commands it registers cannot be read', $run->findingsOf('registration'));
    }

    public function testThisRepositorysConfigAndKernelPassTheGate(): void
    {
        $home = dirname(__DIR__, 2);
        $sandbox = $this->emptySandbox();
        new Filesystem()->mirror($home.'/config', $sandbox->root.'/config');
        $sandbox->write('src/Kernel.php', (string) file_get_contents($home.'/src/Kernel.php'));

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->passed('registration'), $run->output());
    }

    public function testAConfigFileThatIsNoValidYamlFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/services.yaml', "services:\n  - [unclosed\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('config/services.yaml: not valid YAML, so the routes and commands it registers cannot be read', $run->findingsOf('registration'));
    }

    public function testAConfigFileThatIsNoValidPhpFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/routes/demo.php', "<?php\nreturn static function (\$routes) {\n");

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('config/routes/demo.php: not valid PHP, so the routes and commands it registers cannot be read', $run->findingsOf('registration'));
    }

    public function testAConfigFileLinkedFromOutsideTheCheckoutFailsTheGateWithoutShowingItsContents(): void
    {
        $outside = $this->emptySandbox();
        $outside->write('outside.yaml', "value: \"synthetic-marker\\D\"\n");
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/.keep', '');
        $sandbox->symlink('config/services.yaml', $outside->root.'/outside.yaml');

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('config/services.yaml: points outside the checkout, so the routes and commands it registers are not read', $run->findingsOf('registration'));
        self::assertStringNotContainsString('synthetic-marker', $run->output());
    }

    public function testAConfigFileLinkedInsideTheCheckoutIsReadThroughTheLink(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('routing/demo.yaml', "demo:\n    path: /demo\n    controller: ".self::CONTROLLER."\n");
        $sandbox->write('config/.keep', '');
        $sandbox->symlink('config/routes.yaml', '../routing/demo.yaml');

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('config/routes.yaml: route "demo" registers '.self::CONTROLLER.' '.self::ROUTE_RULE, $run->findingsOf('registration'));
    }

    public function testAnUnreadableConfigFileFailsTheGate(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/services.yaml', "services: ~\n");
        chmod($sandbox->root.'/config/services.yaml', 0o000);

        $run = $sandbox->check('--only=registration');

        self::assertTrue($run->failed('registration'), $run->output());
        self::assertStringContainsString('config/services.yaml: not readable', $run->findingsOf('registration'));
    }
}
