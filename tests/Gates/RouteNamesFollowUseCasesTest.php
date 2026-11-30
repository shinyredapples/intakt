<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController;
use Intakt\Core\Dashboard\UseCase\ShowReview\ShowReviewController;
use Intakt\Core\Dashboard\UseCase\ShowReviewRecord\ShowReviewRecordController;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use Intakt\Gates\Routing\UseCaseRouteNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(RouteNamesFollowUseCases::class)]
#[CoversClass(UseCaseRouteNames::class)]
final class RouteNamesFollowUseCasesTest extends TestCase
{
    private const string SHOW_DEMO = 'Intakt\Core\Dashboard\UseCase\PlayDemo\ShowDemoController';
    private const string ROUTE_CASING = 'Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController';
    private const string ROUTE_ALIAS = 'Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController';
    private const string UNRESOLVED = 'which names no service or class the booted console can load: name an existing service ID or controller class, so the route name can be <module>_<use_case>.';

    public function testARouteNamedAfterItsModuleAndUseCaseFolderIsAccepted(): void
    {
        $routes = $this->routes(['dashboard_show_review_record' => ShowReviewRecordController::class]);

        self::assertSame([], new RouteNamesFollowUseCases([], [ShowReviewRecordController::class => ShowReviewRecordController::class], [])->findingsIn($routes));
    }

    public function testAControllerGivenWithItsMethodIsCheckedLikeAnInvokableOne(): void
    {
        $routes = $this->routes(['dashboard_show_review' => ShowReviewController::class.'::show']);

        self::assertSame([], new RouteNamesFollowUseCases([], [ShowReviewController::class => ShowReviewController::class], [])->findingsIn($routes));
    }

    public function testARouteNamedAfterAnotherUseCaseIsRejectedWithTheExpectedName(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => self::SHOW_DEMO]);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\ShowDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            new RouteNamesFollowUseCases([], [self::SHOW_DEMO => self::SHOW_DEMO], [])->findingsIn($routes),
        );
    }

    public function testASecondRouteServedFromTheSameUseCaseFolderIsRejected(): void
    {
        $routes = $this->routes([
            'dashboard_show_review' => ShowReviewController::class,
            'dashboard_show_review_record' => ShowReviewController::class.'::record',
        ]);

        self::assertCount(1, new RouteNamesFollowUseCases([], [ShowReviewController::class => ShowReviewController::class], [])->findingsIn($routes));
    }

    public function testAPluginControllerIsNamedAfterItsPluginModule(): void
    {
        $controller = 'Intakt\Plugin\GitHubWorkSource\UseCase\ReceiveHook\ReceiveHookController';
        $routes = $this->routes(['git_hub_work_source_receive_hook' => $controller]);

        self::assertSame([], new RouteNamesFollowUseCases([], [$controller => $controller], [])->findingsIn($routes));
    }

    public function testAControllerOutsideAUseCaseFolderIsRejected(): void
    {
        $controller = 'Intakt\Core\Dashboard\Infrastructure\HealthController';
        $routes = $this->routes(['dashboard_health' => $controller]);

        $findings = new RouteNamesFollowUseCases([], [$controller => $controller], [])->findingsIn($routes);

        self::assertCount(1, $findings);
        self::assertStringContainsString('not in a UseCase/<Name>/ folder', $findings[0]);
    }

    public function testAUseCaseFolderNestedBelowTheModuleIsRejected(): void
    {
        $controller = 'Intakt\Core\Dashboard\Pages\UseCase\ShowDemo\ShowDemoController';
        $routes = $this->routes(['pages_show_demo' => $controller]);

        $findings = new RouteNamesFollowUseCases([], [$controller => $controller], [])->findingsIn($routes);

        self::assertCount(1, $findings);
        self::assertStringContainsString('not in a UseCase/<Name>/ folder directly inside its module', $findings[0]);
    }

    public function testAControllerWrittenWithALeadingBackslashIsCheckedToo(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '\\'.self::SHOW_DEMO]);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", new RouteNamesFollowUseCases([], [self::SHOW_DEMO => self::SHOW_DEMO], [])->findingsIn($routes)));
    }

    public function testAControllerWrittenWithALeadingBackslashIsAcceptedUnderItsUseCaseName(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => '\\'.PlayDemoController::class]);

        self::assertSame([], new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes));
    }

    public function testAControllerGivenAsClassAndMethodListIsRejectedWithTheExpectedName(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => [PlayDemoController::class, '__invoke']]);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes),
        );
    }

    public function testAControllerListWithALeadingBackslashIsAcceptedUnderItsUseCaseName(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => ['\\'.PlayDemoController::class, '__invoke']]);

        self::assertSame([], new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes));
    }

    public function testAControllerListWhoseFirstElementIsNoClassNameIsIgnored(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => [new stdClass(), '__invoke']]);

        self::assertSame([], new RouteNamesFollowUseCases([], [], [])->findingsIn($routes));
    }

    public function testAControllerGivenAsAServiceIdIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $controller = 'Intakt\Core\Dashboard\UseCase\RouteServiceProbe\RouteServiceProbeController';
        $routes = $this->routes(['dashboard_wrong' => 'dashboard.route_service_probe::__invoke']);
        $rule = new RouteNamesFollowUseCases(['dashboard.route_service_probe' => $controller], [$controller => $controller], []);

        self::assertStringContainsString('must be named "dashboard_route_service_probe"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerGivenAsAServiceIdIsAcceptedUnderTheUseCaseNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => ['dashboard.play_demo', '__invoke']]);

        self::assertSame([], new RouteNamesFollowUseCases(['dashboard.play_demo' => PlayDemoController::class], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes));
    }

    public function testAControllerGivenAsANumericServiceIdIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '123']);
        $listing = json_decode('{"definitions":{"123":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{}}', true, 512, JSON_THROW_ON_ERROR);
        $rule = new RouteNamesFollowUseCases(RouteNamesFollowUseCases::classOfServiceFrom($listing) ?? [], [PlayDemoController::class => PlayDemoController::class], []);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerGivenAsANumericServiceIdWithItsMethodIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '123::__invoke']);
        $listing = json_decode('{"definitions":{"123":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{}}', true, 512, JSON_THROW_ON_ERROR);
        $rule = new RouteNamesFollowUseCases(RouteNamesFollowUseCases::classOfServiceFrom($listing) ?? [], [PlayDemoController::class => PlayDemoController::class], []);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerGivenAsANumericAliasOfANumericServiceIdIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => ['456', '__invoke']]);
        $listing = json_decode('{"definitions":{"123":{"class":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\PlayDemo\\\\PlayDemoController"}},"aliases":{"456":{"service":"123","public":true}}}', true, 512, JSON_THROW_ON_ERROR);
        $rule = new RouteNamesFollowUseCases(RouteNamesFollowUseCases::classOfServiceFrom($listing) ?? [], [PlayDemoController::class => PlayDemoController::class], []);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerWrittenInLowerCaseIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_wrong' => strtolower(PlayDemoController::class).'::__invoke']);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes)));
    }

    public function testAControllerWrittenInLowerCaseIsAcceptedUnderTheUseCaseNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => strtolower(PlayDemoController::class)]);

        self::assertSame([], new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes));
    }

    public function testAServiceClassSpelledInAnotherCaseIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_routecasing' => 'demo.casing::__invoke']);
        $rule = new RouteNamesFollowUseCases(
            ['demo.casing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController'],
            ['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController' => self::ROUTE_CASING],
            [],
        );

        self::assertStringContainsString('must be named "dashboard_route_casing"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAServiceClassSpelledInAnotherCaseIsAcceptedUnderTheUseCaseNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_casing' => 'demo.casing::__invoke']);
        $rule = new RouteNamesFollowUseCases(
            ['demo.casing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController'],
            ['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController' => self::ROUTE_CASING],
            [],
        );

        self::assertSame([], $rule->findingsIn($routes));
    }

    public function testTheControllerNamesToReflectIncludeAFunctionNamedByAServiceIdToo(): void
    {
        $routes = $this->routes(['health' => '\route_health', 'dashboard_play_demo' => 'demo.play::__invoke']);

        $names = new RouteNamesFollowUseCases(['route_health' => PlayDemoController::class, 'demo.play' => PlayDemoController::class], [], [])->controllerNamesIn($routes);

        self::assertSame([PlayDemoController::class, 'route_health'], $names);
    }

    public function testAControllerNamingADeclaredFunctionOutsideTheIntaktNamespaceIsIgnored(): void
    {
        $routes = $this->routes(['health' => '\route_health']);

        self::assertSame([], new RouteNamesFollowUseCases([], [], ['route_health'])->findingsIn($routes));
    }

    public function testAControllerNamingADeclaredFunctionIsJudgedByTheServiceOfThatNameToo(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => 'route_health']);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by '.PlayDemoController::class.', so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            new RouteNamesFollowUseCases(['route_health' => PlayDemoController::class], [PlayDemoController::class => PlayDemoController::class], ['route_health'])->findingsIn($routes),
        );
    }

    public function testAControllerNamingADeclaredFunctionIsAcceptedUnderTheUseCaseNameOfTheServiceOfThatName(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => 'route_health']);

        self::assertSame([], new RouteNamesFollowUseCases(['route_health' => PlayDemoController::class], [PlayDemoController::class => PlayDemoController::class], ['route_health'])->findingsIn($routes));
    }

    public function testAFactoryServiceWhoseConfiguredClassIsAnInterfaceIsRejectedEvenWhenAFunctionOfThatNameIsDeclared(): void
    {
        $routes = $this->routes(['health' => 'route_health']);
        $rule = new RouteNamesFollowUseCases(['route_health' => 'Intakt\Core\Dashboard\Contract\ServesHealth'], [], ['route_health']);

        self::assertSame(['Route "health" is served by route_health, '.self::UNRESOLVED], $rule->findingsIn($routes));
    }

    public function testAControllerNamingADeclaredFunctionInsideAUseCaseFolderIsRejectedWithTheExpectedName(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => 'intakt\Core\Dashboard\UseCase\PlayDemo\play_demo']);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\play_demo, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            new RouteNamesFollowUseCases([], [], ['Intakt\Core\Dashboard\UseCase\PlayDemo\play_demo'])->findingsIn($routes),
        );
    }

    public function testAFunctionWrittenWithTwoLeadingBackslashesIsRejectedBecauseTheGateRequiresTheCanonicalSpelling(): void
    {
        $routes = $this->routes(['health' => '\\\\route_health']);

        self::assertSame(['Route "health" is served by \route_health, '.self::UNRESOLVED], new RouteNamesFollowUseCases([], [], ['route_health'])->findingsIn($routes));
    }

    public function testAClassWrittenWithTwoLeadingBackslashesIsRejectedBecauseTheGateRequiresTheCanonicalSpelling(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => '\\\\'.PlayDemoController::class.'::__invoke']);

        self::assertSame(['Route "dashboard_play_demo" is served by \\'.PlayDemoController::class.', '.self::UNRESOLVED], new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes));
    }

    public function testAServiceIdWrittenWithTwoLeadingBackslashesIsRejectedEvenWhenAServiceHasTheIdWithOne(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '\\\\demo.play::__invoke']);
        $rule = new RouteNamesFollowUseCases(['demo.play' => PlayDemoController::class, '\demo.play' => stdClass::class], [PlayDemoController::class => PlayDemoController::class, stdClass::class => stdClass::class], []);

        self::assertSame(['Route "dashboard_show_demo" is served by \demo.play, '.self::UNRESOLVED], $rule->findingsIn($routes));
    }

    public function testAClassAndMethodNamingADeclaredFunctionIsRejectedAsUnresolved(): void
    {
        $routes = $this->routes(['health' => 'route_health::__invoke']);

        self::assertSame(['Route "health" is served by route_health, '.self::UNRESOLVED], new RouteNamesFollowUseCases([], [], ['route_health'])->findingsIn($routes));
    }

    public function testTheControllerClassesToReflectAreEveryClassTheRoutesResolveTo(): void
    {
        $routes = $this->routes([
            'dashboard_routecasing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController::__invoke',
            'dashboard_play_demo' => 'demo.play::__invoke',
            'dashboard_play_demo_again' => [PlayDemoController::class, '__invoke'],
            'dashboard_play_demo_lower' => '\\'.strtolower(PlayDemoController::class),
            '_wdt' => 'web_profiler.controller.profiler::toolbarAction',
            'mcp_endpoint' => 'Mcp\Server\Controller',
        ]);

        $classes = new RouteNamesFollowUseCases(['demo.play' => PlayDemoController::class], [], [])->controllerNamesIn($routes);

        self::assertSame(
            ['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController', PlayDemoController::class, strtolower(PlayDemoController::class), 'web_profiler.controller.profiler', 'Mcp\Server\Controller'],
            $classes,
        );
    }

    public function testAControllerClassThatIsNotDeclaredIsRejectedAsUnresolved(): void
    {
        $routes = $this->routes(['dashboard_wrong' => 'intakt\Core\Dashboard\UseCase\RouteCaseProbe\RouteCaseProbeController::__invoke']);

        self::assertSame(
            ['Route "dashboard_wrong" is served by intakt\Core\Dashboard\UseCase\RouteCaseProbe\RouteCaseProbeController, '.self::UNRESOLVED],
            new RouteNamesFollowUseCases([], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes),
        );
    }

    public function testAControllerNamingAnUnknownServiceIdIsRejectedAsUnresolved(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => 'dashboard.no_such_service::__invoke']);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by dashboard.no_such_service, '.self::UNRESOLVED],
            new RouteNamesFollowUseCases(['dashboard.play_demo' => PlayDemoController::class], [PlayDemoController::class => PlayDemoController::class], [])->findingsIn($routes),
        );
    }

    public function testAPlainControllerNameThatResolvesToNothingIsRejectedAsUnresolved(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => 'no_such_controller']);

        self::assertSame(['Route "dashboard_show_demo" is served by no_such_controller, '.self::UNRESOLVED], new RouteNamesFollowUseCases([], [], [])->findingsIn($routes));
    }

    public function testAServiceWhoseConfiguredClassCannotBeLoadedIsRejectedAsUnresolved(): void
    {
        $routes = $this->routes(['dashboard_gone' => 'dashboard.gone::__invoke']);
        $rule = new RouteNamesFollowUseCases(['dashboard.gone' => 'Intakt\Core\Dashboard\UseCase\Gone\GoneController'], [], []);

        self::assertSame(['Route "dashboard_gone" is served by dashboard.gone, '.self::UNRESOLVED], $rule->findingsIn($routes));
    }

    public function testAControllerResolvingToADeclaredClassOutsideTheIntaktNamespaceIsIgnored(): void
    {
        $profiler = 'Symfony\Bundle\WebProfilerBundle\Controller\ProfilerController';
        $routes = $this->routes(['_wdt' => 'web_profiler.controller.profiler::toolbarAction', 'mcp_endpoint' => 'Mcp\Server\Controller']);
        $rule = new RouteNamesFollowUseCases(['web_profiler.controller.profiler' => $profiler], [$profiler => $profiler, 'Mcp\Server\Controller' => 'Mcp\Server\Controller'], []);

        self::assertSame([], $rule->findingsIn($routes));
    }

    public function testAControllerNamedThroughAClassAliasIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_alias' => self::ROUTE_ALIAS.'::__invoke']);
        $rule = new RouteNamesFollowUseCases([], [self::ROUTE_ALIAS => self::ROUTE_CASING], []);

        self::assertSame(
            ['Route "dashboard_route_alias" is served by '.self::ROUTE_ALIAS.', an alias of the class '.self::ROUTE_CASING.': name the declared class in the route or its service definition, and name the route "dashboard_route_casing" (<module>_<use_case>).'],
            $rule->findingsIn($routes),
        );
    }

    public function testAControllerNamedThroughAClassAliasIsRejectedEvenUnderTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_casing' => self::ROUTE_ALIAS.'::__invoke']);
        $rule = new RouteNamesFollowUseCases([], [self::ROUTE_ALIAS => self::ROUTE_CASING], []);

        self::assertSame(
            ['Route "dashboard_route_casing" is served by '.self::ROUTE_ALIAS.', an alias of the class '.self::ROUTE_CASING.': name the declared class in the route or its service definition.'],
            $rule->findingsIn($routes),
        );
    }

    public function testAControllerNamedThroughANumericClassAliasIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_alias' => '123::__invoke']);
        $reflected = json_decode('{"123":"Intakt\\\\Core\\\\Dashboard\\\\UseCase\\\\RouteCasing\\\\FixtureController"}', true, 512, JSON_THROW_ON_ERROR);
        $rule = new RouteNamesFollowUseCases([], $reflected, []);

        self::assertStringContainsString('name the route "dashboard_route_casing"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerNamedThroughAnIntaktAliasOfAClassDeclaredOutsideIntaktIsRejected(): void
    {
        $routes = $this->routes(['dashboard_route_casing' => self::ROUTE_CASING]);
        $rule = new RouteNamesFollowUseCases([], [self::ROUTE_CASING => 'Outside\Probe\FixtureController'], []);

        self::assertSame(
            ['Route "dashboard_route_casing" is served by '.self::ROUTE_CASING.', an alias of the class Outside\Probe\FixtureController: name the declared class in the route or its service definition.'],
            $rule->findingsIn($routes),
        );
    }

    public function testAControllerNamedThroughAnOutsideAliasOfAnIntaktClassIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['health' => 'Outside\Probe\FixtureController']);
        $rule = new RouteNamesFollowUseCases([], ['Outside\Probe\FixtureController' => self::ROUTE_CASING], []);

        self::assertStringContainsString('name the route "dashboard_route_casing"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAControllerNamedThroughAnOutsideAliasOfAClassDeclaredOutsideIntaktIsIgnored(): void
    {
        $routes = $this->routes(['legacy_profiler' => 'Outside\Probe\LegacyController::__invoke']);
        $rule = new RouteNamesFollowUseCases([], ['Outside\Probe\LegacyController' => 'Outside\Probe\FixtureController'], []);

        self::assertSame([], $rule->findingsIn($routes));
    }

    public function testAnOutsideControllerWrittenWithTwoLeadingBackslashesStaysUnresolvedEvenWhenTheConsoleLoadsIt(): void
    {
        $routes = $this->routes(['legacy_profiler' => '\\\\Outside\Probe\FixtureController::__invoke']);
        $rule = new RouteNamesFollowUseCases([], ['\Outside\Probe\FixtureController' => 'Outside\Probe\FixtureController'], []);

        self::assertStringContainsString('which names no service or class the booted console can load', implode("\n", $rule->findingsIn($routes)));
    }

    public function testANumericRouteNameIsRejectedEvenWhenItsControllerResolvesOutsideTheIntaktNamespace(): void
    {
        $routes = new RouteCollection();
        $routes->add('123', new Route('/board', ['_controller' => 'strlen']));

        self::assertSame(['Route "123" has a numeric name, which PHP keeps as an integer array key: give it a name with letters, <module>_<use_case> for an Intakt controller.'], new RouteNamesFollowUseCases([], [], ['strlen'])->findingsIn($routes));
    }

    public function testANumericRouteNameWithoutAControllerIsRejected(): void
    {
        $routes = new RouteCollection();
        $routes->add('123', new Route('/'));

        self::assertCount(1, new RouteNamesFollowUseCases([], [], [])->findingsIn($routes));
    }

    public function testARouteWithoutAControllerStringIsIgnored(): void
    {
        $routes = new RouteCollection();
        $routes->add('redirect', new Route('/'));

        self::assertSame([], new RouteNamesFollowUseCases([], [], [])->findingsIn($routes));
    }

    /**
     * @param array<string, string|list<mixed>> $controllers
     */
    private function routes(array $controllers): RouteCollection
    {
        $routes = new RouteCollection();

        foreach ($controllers as $name => $controller) {
            $routes->add($name, new Route('/'.$name, ['_controller' => $controller]));
        }

        return $routes;
    }
}
