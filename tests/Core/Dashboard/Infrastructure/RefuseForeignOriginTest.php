<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\FormPress;
use Intakt\Core\Dashboard\Infrastructure\RefuseForeignOrigin;
use Intakt\Core\Dashboard\UseCase\ListProjects\ListProjectsController;
use Intakt\Core\Dashboard\UseCase\PlayDemo\PlayDemoController;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardPageTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(RefuseForeignOrigin::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(FormPress::class)]
#[UsesClass(ListProjectsController::class)]
#[UsesClass(PlayDemoController::class)]
final class RefuseForeignOriginTest extends DashboardPageTestCase
{
    private const string FORM_REFUSAL = 'The form token is missing or wrong, so the demo run was not started.';

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignOrigins(): iterable
    {
        yield 'another site' => ['http://attacker.example'];
        yield 'an opaque origin' => ['null'];
        yield 'loopback on another port' => ['http://localhost:7781'];
        yield 'a name that starts like loopback' => ['http://localhost.attacker.example:7780'];
    }

    #[DataProvider('foreignOrigins')]
    public function testAWriteWhoseOriginIsNotTheDashboardIsRefused(string $origin): void
    {
        $this->browser->request('POST', '/demo', server: ['HTTP_ORIGIN' => $origin]);

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString(self::FORM_REFUSAL, (string) $this->browser->getResponse()->getContent());
    }

    public function testAWriteFromTheDashboardsOwnAddressReachesTheFormCheck(): void
    {
        $this->browser->request('POST', '/demo', server: ['HTTP_ORIGIN' => 'http://localhost:7780']);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString(self::FORM_REFUSAL, (string) $this->browser->getResponse()->getContent());
    }

    public function testAWriteWithoutAnOriginIsLeftToTheFormCheck(): void
    {
        $this->browser->request('POST', '/demo');

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString(self::FORM_REFUSAL, (string) $this->browser->getResponse()->getContent());
    }

    public function testAReadIsNotJudgedByItsOrigin(): void
    {
        $this->browser->request('GET', '/projects', server: ['HTTP_ORIGIN' => 'http://attacker.example']);

        self::assertResponseIsSuccessful();
    }

    public function testAWriteFromAListedPublicAddressPassesTheOriginCheck(): void
    {
        $event = $this->writeEvent('intakt.lan', 'http://intakt.lan');

        new RefuseForeignOrigin(new DashboardHost(7780, ['intakt.lan']))($event);

        self::assertFalse($event->hasResponse());
    }

    public function testAWriteFromAnotherSiteToAListedPublicAddressIsRefused(): void
    {
        $event = $this->writeEvent('intakt.lan', 'http://attacker.example');

        new RefuseForeignOrigin(new DashboardHost(7780, ['intakt.lan']))($event);

        self::assertSame(403, $event->getResponse()?->getStatusCode());
    }

    public function testAWriteToARouteOfAnotherModuleIsLeftAlone(): void
    {
        $event = $this->writeEvent('localhost:7780', 'http://attacker.example', 'mcp_list_tools');

        new RefuseForeignOrigin(new DashboardHost(7780))($event);

        self::assertFalse($event->hasResponse());
    }

    private function writeEvent(string $host, string $origin, string $route = DashboardRoutes::PLAY_DEMO): RequestEvent
    {
        $request = Request::create('/demo', 'POST', server: ['HTTP_HOST' => $host, 'HTTP_ORIGIN' => $origin]);
        $request->attributes->set('_route', $route);

        return new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
