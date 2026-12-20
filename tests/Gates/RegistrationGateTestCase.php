<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\BootedConsole;
use Intakt\Gates\Mode;
use Intakt\Gates\ScratchDirectory;
use Intakt\Gates\Workspace;

// Because each case boots the fixture's console several times, the cases are split by theme into files of their own, which the test workers run side by side.
abstract class RegistrationGateTestCase extends SandboxTestCase
{
    protected const string CONTROLLER = 'Intakt\Core\Probe\UseCase\ShowProbe\ShowProbeController';
    protected const string ENDPOINT = 'Intakt\Core\Probe\UseCase\ShowProbe\Endpoint';
    protected const string MARKER = 'markeroftheenvironment';
    protected const string UNOBSERVED = 'Routes of '.self::CONTROLLER.' were loaded past the attribute loaders the gate watches, so a config route that replaces one of them cannot be told apart: import the class with the "attribute" type.';
    protected const string REPLACEMENT = 'Route "probe_show_probe" replaces an attribute route of the same name: a route registered in config may not replace one an attribute import loaded, whatever it repeats or changes. Remove the route from config, or give it a name of its own and declare #[Route] on its controller method.';
    protected const string LOST = 'Route "%s" may replace an attribute route whose final name the gate cannot tell, because a loader kept the route but dropped what the gate follows it by, and its name ends with that route\'s name. Remove the route from config or give it a name that does not end with an attribute route\'s name, and import the class with the "attribute" type.';
    protected const string LOST_ANYWHERE = 'Route "%s" may replace an attribute route whose final name the gate cannot tell, because a loader moved or copied that route out of the place the gate follows it by, so a config route under any name may stand in for it. Import the class with the "attribute" type and keep its routes where the import puts them, or remove the route from config.';
    protected const string UNVERIFIED = 'Route "%1$s" of '.self::CONTROLLER.' could not be verified as an attribute route: no #[Route] of a class an attribute import loaded declares its name, path and method. If config registers the route, remove it there and declare #[Route(name: \'%1$s\')] on the controller method; if a factory returns this class, register the class itself as a controller with #[Route].';
    protected const string CHANGED = 'Routes %s differ between the load the kernel\'s boot made and the one the gate made again, so the gate cannot judge a collection that changes between loads: register the same routes, with the same values, on every load.';
    protected const string UNREADABLE = 'the #[Route] attributes of the controllers could not be read in the booted console, so routes registered in config cannot be told from attribute routes: ';
    private const string EMPTY_COMMAND_LISTING = '{"definitions":{},"aliases":{}}';

    final protected function attributeSandbox(): Sandbox
    {
        $sandbox = $this->sandboxWith('registration-attribute');
        $sandbox->useInstalledSymfony();

        return $sandbox;
    }

    // Because a route case declares no application command, its console answers the two command listings with an empty one at once instead of compiling the container twice more; the command cases and one whole-gate case keep the real listings.
    final protected function routeSandbox(): Sandbox
    {
        $sandbox = $this->attributeSandbox();
        $this->replaceIn($sandbox->root.'/bin/console', '$input = new ArgvInput();', "if (in_array('--tag=console.command', \$argv, true)) {\n    echo '".self::EMPTY_COMMAND_LISTING."';\n    exit(0);\n}\n\$input = new ArgvInput();");

        return $sandbox;
    }

    final protected function replaceIn(string $file, string $search, string $replacement): void
    {
        $source = (string) file_get_contents($file);

        self::assertStringContainsString($search, $source);
        file_put_contents($file, str_replace($search, $replacement, $source));
    }

    final protected function importControllerWith(Sandbox $sandbox, string $import): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', "\$routes->import(__DIR__.'/ShowProbeController.php', 'attribute');", $import);
    }

    final protected static function vendorRouteAt(string $name): string
    {
        return $name.":\n    path: /probe\n    controller: Symfony\\Bundle\\FrameworkBundle\\Controller\\RedirectController::urlRedirectAction\n    defaults: {path: /elsewhere}\n";
    }

    final protected static function replacementOf(string $name): string
    {
        return str_replace('"probe_show_probe"', '"'.$name.'"', self::REPLACEMENT);
    }

    final protected function addOwnLoader(string $kernel, string $body): void
    {
        $this->replaceIn($kernel, '->public();', "->public();\n        \$container->services()->set('fixture.own_loader', OwnLoader::class)->tag('routing.loader');");
        $this->replaceIn($kernel, 'final class Kernel', "final class OwnLoader extends \\Symfony\\Component\\Config\\Loader\\Loader\n{\n    public function load(mixed \$resource, ?string \$type = null): mixed\n    {\n        ".$body."\n    }\n\n    public function supports(mixed \$resource, ?string \$type = null): bool\n    {\n        return 'own' === \$type;\n    }\n}\n\nfinal class Kernel");
    }

    final protected function addService(Sandbox $sandbox, string $definition, string $factoryBody): void
    {
        $this->replaceIn($sandbox->root.'/src/Kernel.php', '$container->services()->set(', '$container->services()->'.$definition."->public();\n        \$container->services()->set(");
        $this->replaceIn($sandbox->root.'/src/Kernel.php', 'protected function configureRoutes', "public static function makeController(): object\n    {\n        ".$factoryBody."\n    }\n\n    protected function configureRoutes");
    }

    final protected function listedPathIn(Sandbox $sandbox): ?string
    {
        $cache = ScratchDirectory::create('intakt-registration-test');
        self::assertInstanceOf(ScratchDirectory::class, $cache);

        try {
            $routes = new BootedConsole(new Workspace($sandbox->root, dirname(__DIR__, 2), Mode::Full, null), $cache)->routes();
        } finally {
            $cache->discard();
        }

        return is_string($routes) ? $routes : $routes->get('probe_show_probe')?->getPath();
    }
}
