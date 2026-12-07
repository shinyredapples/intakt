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

// The case #4489 describes: the proxy's name is listed, but MERCURE_PUBLIC_URL keeps its default on localhost, so the Mercure bundle refuses the subscriber cookie and the page has no stream source.
#[CoversClass(LivePageRendering::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(RefuseForeignHost::class)]
#[UsesClass(ListProjectsController::class)]
final class LiveUpdatesOnAProxyWithTheDefaultHubTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    private const string DEFAULT_HUB = 'http://localhost:7781/.well-known/mercure';

    /** @var array<string, mixed> */
    private array $before = [];

    public function testAPageOnTheProxysNameWithTheDefaultHubSaysInWordsWhichSettingToChange(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        $line = $page->filter('main.content > .conn:not([hidden])');
        self::assertCount(1, $line);
        self::assertSame("Live updates can't connect. This page is open at intakt.lan, but MERCURE_PUBLIC_URL sends it to a hub at localhost:7781, on another host name, so it cannot subscribe there. Set MERCURE_PUBLIC_URL to http://intakt.lan/.well-known/mercure, restart Intakt and reload this page. Until then, this page does not update by itself.", $line->filter('p')->text());
    }

    public function testAPageOnTheProxysNameWithAnotherPortNamesThatPortInTheSetting(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'intakt.lan:8080']);

        self::assertStringContainsString('Set MERCURE_PUBLIC_URL to http://intakt.lan:8080/.well-known/mercure,', $page->filter('main.content > .conn:not([hidden])')->text());
    }

    public function testAPageOnTheHubsOwnHostNameShowsNoMismatchWords(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'localhost:7781']);

        self::assertCount(1, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(0, $page->filter('main.content > .conn:not([hidden])'));
    }

    #[Override]
    protected function setUp(): void
    {
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->given('DASHBOARD_PORT', '7781');
        $this->given('DASHBOARD_HOSTS', 'intakt.lan, intakt.lan:8080');
        $this->given('MERCURE_PUBLIC_URL', self::DEFAULT_HUB);
        parent::setUp();
        $this->givenTheDownloadedScriptsExist();
    }

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            if (null === $value) {
                unset($_SERVER[$name], $_ENV[$name]);

                continue;
            }

            $_SERVER[$name] = $_ENV[$name] = $value;
        }

        $this->removeTheStandIns();
        parent::tearDown();
    }

    private function given(string $name, string $value): void
    {
        $this->before[$name] = $_SERVER[$name] ?? null;
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
}
