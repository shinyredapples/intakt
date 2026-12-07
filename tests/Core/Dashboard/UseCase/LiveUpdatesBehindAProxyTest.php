<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\RefuseForeignHost;
use Intakt\Core\Dashboard\UseCase\ListProjects\ListProjectsController;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\HttpFoundation\Cookie;

#[CoversClass(DashboardHost::class)]
#[CoversClass(RefuseForeignHost::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ListProjectsController::class)]
final class LiveUpdatesBehindAProxyTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    private const string PUBLIC_HUB = 'http://intakt.lan/.well-known/mercure';

    /** @var array<string, mixed> */
    private array $before = [];

    public function testAPageAskedForWithAListedHostAnswersWithItsLiveStreamOnThePublicHub(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'alpha');
        self::assertStringStartsWith(self::PUBLIC_HUB.'?', (string) $page->filter('turbo-mercure-stream-source')->attr('src'));
    }

    public function testTheAccessCookieForAListedHttpHostIsPrefixLessWithoutTheSecureFlagAndBelongsToThatHost(): void
    {
        $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan']);

        $cookie = $this->accessCookie();
        self::assertFalse($cookie->isSecure());
        self::assertNull($cookie->getDomain());
        self::assertSame('/.well-known/mercure', $cookie->getPath());
        self::assertTrue($cookie->isHttpOnly());
    }

    public function testAHostThatIsNotListedIsStillRefused(): void
    {
        $this->ledger->startRound('round-1', 'private-project');

        $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'other.lan']);

        self::assertResponseStatusCodeSame(400);
        self::assertStringNotContainsString('private-project', (string) $this->browser->getResponse()->getContent());
    }

    #[Override]
    protected function setUp(): void
    {
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->given('DASHBOARD_HOSTS', 'intakt.lan, intakt.lan:8080');
        $this->given('MERCURE_PUBLIC_URL', self::PUBLIC_HUB);
        parent::setUp();
        $this->givenTheDownloadedScriptsExist();
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        $this->removeTheStandIns();
        parent::tearDown();
    }

    private function given(string $name, string $value): void
    {
        $this->before[$name] = $_SERVER[$name] ?? '';
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    private function accessCookie(): Cookie
    {
        foreach ($this->browser->getResponse()->headers->getCookies() as $cookie) {
            if ('mercure_access_token' === $cookie->getName()) {
                return $cookie;
            }
        }

        self::fail('The page set no subscriber cookie.');
    }
}
