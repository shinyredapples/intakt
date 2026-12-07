<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use Intakt\Core\Dashboard\Infrastructure\RefuseForeignHost;
use Intakt\Core\Dashboard\Infrastructure\RefuseForeignOrigin;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\WebTestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Cookie;

// Through the kernel and the Doctrine ledger on the install's database, because the evidence is what an install behind a proxy answers.
#[Group('persistence')]
#[CoversClass(DashboardHost::class)]
#[CoversClass(RefuseForeignHost::class)]
#[CoversClass(RefuseForeignOrigin::class)]
#[UsesClass(LedgerEvent::class)]
final class LiveUpdatesBehindAProxyOnSqliteTest extends WebTestCase
{
    use DownloadedScriptStandIns;

    private const string PUBLIC_HUB = 'http://intakt.lan/.well-known/mercure';

    private KernelBrowser $browser;

    /** @var array<string, mixed> */
    private array $before = [];

    public function testAPageAskedForWithAListedHostShowsTheStoredProjectAndStreamsFromThePublicHub(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan']);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'alpha');
        self::assertStringStartsWith(self::PUBLIC_HUB.'?', (string) $page->filter('turbo-mercure-stream-source')->attr('src'));
    }

    public function testTheAccessCookieForAListedHttpHostIsPrefixLessWithoutTheSecureFlag(): void
    {
        $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan']);

        $cookie = $this->accessCookie();
        self::assertFalse($cookie->isSecure());
        self::assertNull($cookie->getDomain());
        self::assertSame('/.well-known/mercure', $cookie->getPath());
        self::assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
    }

    public function testAnUnlistedHostGetsNeitherThePageNorTheStoredProject(): void
    {
        $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'other.lan']);

        self::assertResponseStatusCodeSame(400);
        self::assertStringNotContainsString('alpha', (string) $this->browser->getResponse()->getContent());
    }

    public function testAWriteFromAnotherSiteToTheListedHostIsRefused(): void
    {
        $this->browser->request('POST', '/demo', server: ['HTTP_HOST' => 'intakt.lan', 'HTTP_ORIGIN' => 'http://attacker.example']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAWriteFromHttpsOnTheListedNameOfAnHttpDashboardIsRefused(): void
    {
        $this->browser->request('POST', '/demo', server: ['HTTP_HOST' => 'intakt.lan', 'HTTP_ORIGIN' => 'https://intakt.lan']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testAWriteFromTheListedHostItselfReachesTheFormCheck(): void
    {
        $this->browser->request('POST', '/demo', server: ['HTTP_HOST' => 'intakt.lan', 'HTTP_ORIGIN' => 'http://intakt.lan']);

        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('The form token is missing or wrong', (string) $this->browser->getResponse()->getContent());
    }

    #[Override]
    protected function setUp(): void
    {
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->given('DASHBOARD_HOSTS', 'intakt.lan');
        $this->given('MERCURE_PUBLIC_URL', self::PUBLIC_HUB);
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        self::clockAt('2026-10-28T12:00:00+00:00');
        EmptyDatabase::rowsIn(self::getContainer());
        $this->givenTheDownloadedScriptsExist();

        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::ReviewStarted, json_encode(['round' => 'round-1', 'project' => 'alpha', 'reviewers' => 2], JSON_THROW_ON_ERROR)))->succeeded());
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
