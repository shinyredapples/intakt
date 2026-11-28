<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController;
use Intakt\Core\Dashboard\UseCase\ShowReview\ShowReviewController;
use Intakt\Core\Dashboard\UseCase\ShowReviewRecord\ShowReviewRecordController;
use Intakt\Gates\Routing\RouteNamesFollowUseCases;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

#[CoversClass(RouteNamesFollowUseCases::class)]
final class RouteNamesFollowUseCasesTest extends TestCase
{
    private const string CASING_CONTROLLER = 'Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController';

    public function testARouteNamedAfterItsModuleAndUseCaseFolderIsAccepted(): void
    {
        $routes = $this->routes(['dashboard_show_review_record' => ShowReviewRecordController::class]);

        self::assertSame([], $this->findingsAmongDeclared($routes));
    }

    public function testAControllerGivenWithItsMethodIsCheckedLikeAnInvokableOne(): void
    {
        $routes = $this->routes(['dashboard_show_review' => ShowReviewController::class.'::show']);

        self::assertSame([], $this->findingsAmongDeclared($routes));
    }

    public function testARouteNamedAfterAnotherUseCaseIsRejectedWithTheExpectedName(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => 'Intakt\Core\Dashboard\UseCase\PlayDemo\ShowDemoController']);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\ShowDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            $this->findingsAmongDeclared($routes),
        );
    }

    public function testASecondRouteServedFromTheSameUseCaseFolderIsRejected(): void
    {
        $routes = $this->routes([
            'dashboard_show_review' => ShowReviewController::class,
            'dashboard_show_review_record' => ShowReviewController::class.'::record',
        ]);

        self::assertCount(1, $this->findingsAmongDeclared($routes));
    }

    public function testAPluginControllerIsNamedAfterItsPluginModule(): void
    {
        $routes = $this->routes(['git_hub_work_source_receive_hook' => 'Intakt\Plugin\GitHubWorkSource\UseCase\ReceiveHook\ReceiveHookController']);

        self::assertSame([], $this->findingsAmongDeclared($routes));
    }

    public function testAControllerOutsideAUseCaseFolderIsRejected(): void
    {
        $routes = $this->routes(['dashboard_health' => 'Intakt\Core\Dashboard\Infrastructure\HealthController']);

        $findings = $this->findingsAmongDeclared($routes);

        self::assertCount(1, $findings);
        self::assertStringContainsString('not in a UseCase/<Name>/ folder', $findings[0]);
    }

    public function testAUseCaseFolderNestedBelowTheModuleIsRejected(): void
    {
        $routes = $this->routes(['pages_show_demo' => 'Intakt\Core\Dashboard\Pages\UseCase\ShowDemo\ShowDemoController']);

        $findings = $this->findingsAmongDeclared($routes);

        self::assertCount(1, $findings);
        self::assertStringContainsString('not in a UseCase/<Name>/ folder directly inside its module', $findings[0]);
    }

    public function testAControllerWrittenWithALeadingBackslashIsCheckedToo(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '\Intakt\Core\Dashboard\UseCase\PlayDemo\ShowDemoController']);

        self::assertStringContainsString('must be named "dashboard_play_demo"', implode("\n", $this->findingsAmongDeclared($routes)));
    }

    public function testAControllerWrittenWithALeadingBackslashIsAcceptedUnderItsUseCaseName(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => '\\'.PlayDemoController::class]);

        self::assertSame([], $this->findingsAmongDeclared($routes));
    }

    public function testAControllerGivenAsClassAndMethodListIsRejectedWithTheExpectedName(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => [PlayDemoController::class, '__invoke']]);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            $this->findingsAmongDeclared($routes),
        );
    }

    public function testAControllerListWithALeadingBackslashIsAcceptedUnderItsUseCaseName(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => ['\\'.PlayDemoController::class, '__invoke']]);

        self::assertSame([], $this->findingsAmongDeclared($routes));
    }

    public function testAControllerListWhoseFirstElementIsNoClassNameIsIgnored(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => [new stdClass(), '__invoke']]);

        self::assertSame([], new RouteNamesFollowUseCases([], [])->findingsIn($routes));
    }

    public function testAControllerGivenAsAServiceIdIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_wrong' => 'dashboard.route_service_probe::__invoke']);

        $findings = $this->findingsAmongDeclared($routes, ['dashboard.route_service_probe' => 'Intakt\Core\Dashboard\UseCase\RouteServiceProbe\RouteServiceProbeController']);

        self::assertStringContainsString('must be named "dashboard_route_service_probe"', implode("\n", $findings));
    }

    public function testAControllerGivenAsAServiceIdIsAcceptedUnderTheUseCaseNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => ['dashboard.play_demo', '__invoke']]);

        self::assertSame([], $this->findingsAmongDeclared($routes, ['dashboard.play_demo' => PlayDemoController::class]));
    }

    public function testARouteServedThroughANumericServiceIdIsRejectedWithTheNameOfItsServiceClass(): void
    {
        $routes = $this->routes(['dashboard_show_demo' => '123::__invoke']);

        self::assertSame(
            ['Route "dashboard_show_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            $this->findingsAmongDeclared($routes, [123 => PlayDemoController::class]),
        );
    }

    public function testAControllerWrittenInLowerCaseIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_wrong' => strtolower(PlayDemoController::class).'::__invoke']);
        $rule = new RouteNamesFollowUseCases([], [strtolower(PlayDemoController::class) => PlayDemoController::class]);

        self::assertSame(
            ['Route "dashboard_wrong" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController, so it must be named "dashboard_play_demo" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.'],
            $rule->findingsIn($routes),
        );
    }

    public function testAControllerWrittenInLowerCaseIsAcceptedUnderTheUseCaseNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => strtolower(PlayDemoController::class)]);

        self::assertSame([], new RouteNamesFollowUseCases([], [strtolower(PlayDemoController::class) => PlayDemoController::class])->findingsIn($routes));
    }

    public function testAServiceClassSpelledInAnotherCaseIsRejectedWithTheNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_routecasing' => 'demo.casing::__invoke']);
        $rule = new RouteNamesFollowUseCases(
            ['demo.casing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController'],
            ['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController' => self::CASING_CONTROLLER],
        );

        self::assertStringContainsString('must be named "dashboard_route_casing"', implode("\n", $rule->findingsIn($routes)));
    }

    public function testAServiceClassSpelledInAnotherCaseIsAcceptedUnderTheUseCaseNameOfItsDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_casing' => 'demo.casing::__invoke']);
        $rule = new RouteNamesFollowUseCases(
            ['demo.casing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController'],
            ['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController' => self::CASING_CONTROLLER],
        );

        self::assertSame([], $rule->findingsIn($routes));
    }

    public function testARouteServedThroughAClassAliasIsRejectedWithTheNameOfTheDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_alias' => 'Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController::__invoke']);
        $rule = new RouteNamesFollowUseCases([], ['Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController' => self::CASING_CONTROLLER]);

        self::assertSame(
            [
                'Route "dashboard_route_alias" is served by Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController, a class alias of Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController: name the controller by the class it declares, so the route name follows the folder the class is declared in.',
                'Route "dashboard_route_alias" is served by Intakt\Core\Dashboard\UseCase\RouteCasing\FixtureController, so it must be named "dashboard_route_casing" (<module>_<use_case>): rename the route, or move the controller into the UseCase/<Name>/ folder the name says.',
            ],
            $rule->findingsIn($routes),
        );
    }

    public function testARouteServedThroughAClassAliasIsRejectedEvenWhenNamedAfterTheDeclaredClass(): void
    {
        $routes = $this->routes(['dashboard_route_casing' => 'Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController']);
        $rule = new RouteNamesFollowUseCases([], ['Intakt\Core\Dashboard\UseCase\RouteAlias\FixtureController' => self::CASING_CONTROLLER]);

        self::assertStringContainsString('a class alias of '.self::CASING_CONTROLLER, implode("\n", $rule->findingsIn($routes)));
    }

    public function testARouteServedThroughAnIntaktAliasOfAClassDeclaredOutsideIntaktIsRejected(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => 'Intakt\Core\Dashboard\UseCase\PlayDemo\FixtureController::__invoke']);
        $rule = new RouteNamesFollowUseCases([], ['Intakt\Core\Dashboard\UseCase\PlayDemo\FixtureController' => 'Fixture\Outside\FixtureController']);

        self::assertSame(
            ['Route "dashboard_play_demo" is served by Intakt\Core\Dashboard\UseCase\PlayDemo\FixtureController, a class alias of Fixture\Outside\FixtureController: name the controller by the class it declares, so the route name follows the folder the class is declared in.'],
            $rule->findingsIn($routes),
        );
    }

    public function testAControllerNamedAndDeclaredOutsideIntaktUnderDifferentNamesIsIgnored(): void
    {
        $routes = $this->routes(['mcp_endpoint' => 'Mcp\Server\AliasController']);

        self::assertSame([], new RouteNamesFollowUseCases([], ['Mcp\Server\AliasController' => 'Mcp\Server\Controller'])->findingsIn($routes));
    }

    public function testARouteWhoseServiceIdResolvesToNoDeclaredClassIsRejected(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => 'dashboard.missing::__invoke']);

        self::assertSame(
            ['Route "dashboard_play_demo" is served by dashboard.missing, which is no declared class and no service of one: name the controller by a class that exists or by the ID of a service whose class does, so the route name can be checked against <module>_<use_case>.'],
            new RouteNamesFollowUseCases([], [])->findingsIn($routes),
        );
    }

    public function testARouteWhoseServiceClassIsNotDeclaredIsRejected(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => 'dashboard.play_demo::__invoke']);

        $findings = new RouteNamesFollowUseCases(['dashboard.play_demo' => 'Intakt\Core\Dashboard\UseCase\PlayDemo\GoneController'], [])->findingsIn($routes);

        self::assertStringContainsString('served by Intakt\Core\Dashboard\UseCase\PlayDemo\GoneController, which is no declared class', implode("\n", $findings));
    }

    public function testARouteWhoseControllerClassIsNotDeclaredIsRejected(): void
    {
        $routes = $this->routes(['dashboard_play_demo' => 'intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController::__invoke']);

        self::assertStringContainsString('which is no declared class', implode("\n", new RouteNamesFollowUseCases([], [])->findingsIn($routes)));
    }

    public function testAnUnresolvedControllerOutsideTheIntaktNamespaceIsRejectedToo(): void
    {
        $routes = $this->routes(['mcp_endpoint' => 'Mcp\Server\MissingController']);

        self::assertStringContainsString('served by Mcp\Server\MissingController, which is no declared class', implode("\n", new RouteNamesFollowUseCases([], [])->findingsIn($routes)));
    }

    public function testTheControllerClassesToReflectAreEveryClassTheRoutesResolveTo(): void
    {
        $routes = $this->routes([
            'dashboard_routecasing' => 'Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController::__invoke',
            'dashboard_play_demo' => 'demo.play::__invoke',
            'dashboard_play_demo_again' => '\\'.strtolower(PlayDemoController::class),
            'dashboard_play_demo_listed' => [PlayDemoController::class, '__invoke'],
            '_wdt' => 'web_profiler.controller.profiler::toolbarAction',
            'numeric' => '123',
        ]);

        $classes = new RouteNamesFollowUseCases(['demo.play' => PlayDemoController::class], [])->controllerClassesIn($routes);

        self::assertSame(['Intakt\Core\Dashboard\UseCase\Routecasing\FixtureController', PlayDemoController::class, strtolower(PlayDemoController::class), 'web_profiler.controller.profiler', '123'], $classes);
    }

    public function testAControllerOutsideTheIntaktNamespaceThatResolvesToADeclaredClassIsIgnored(): void
    {
        $routes = $this->routes(['_wdt' => 'web_profiler.controller.profiler::toolbarAction', 'mcp_endpoint' => 'Mcp\Server\Controller']);

        self::assertSame([], $this->findingsAmongDeclared($routes, ['web_profiler.controller.profiler' => 'Symfony\Bundle\WebProfilerBundle\Controller\ProfilerController']));
    }

    public function testARouteWithoutAControllerStringIsIgnored(): void
    {
        $routes = new RouteCollection();
        $routes->add('redirect', new Route('/'));

        self::assertSame([], new RouteNamesFollowUseCases([], [])->findingsIn($routes));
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

    /**
     * @param array<array-key, string> $classOfService
     *
     * @return list<string>
     */
    private function findingsAmongDeclared(RouteCollection $routes, array $classOfService = []): array
    {
        $used = new RouteNamesFollowUseCases($classOfService, [])->controllerClassesIn($routes);

        return new RouteNamesFollowUseCases($classOfService, array_combine($used, $used))->findingsIn($routes);
    }
}
