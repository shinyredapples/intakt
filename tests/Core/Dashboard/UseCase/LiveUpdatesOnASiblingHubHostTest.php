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

// A hub on a sibling name of the page shares a parent domain with it, so the Mercure bundle can set the subscriber cookie there and the host names are no reason for a page without live updates.
#[CoversClass(LivePageRendering::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(RefuseForeignHost::class)]
#[UsesClass(ListProjectsController::class)]
final class LiveUpdatesOnASiblingHubHostTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    /** @var array<string, mixed> */
    private array $before = [];

    public function testAPageWithAHubOnASiblingHostNameSubscribesThere(): void
    {
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->bootTheDashboard();

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'board.example.test']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(0, $page->filter('main.content > .conn:not([hidden])'));
    }

    public function testAPageThatCannotSubscribeWithoutASigningKeyDoesNotBlameTheHubsHostName(): void
    {
        $this->given('MERCURE_JWT_SECRET', '');
        $this->bootTheDashboard();

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'board.example.test']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(0, $page->filter('main.content > .conn:not([hidden])'));
    }

    public function testAPageWithoutASigningKeyDoesNotBlameAHubOnAnotherDomainEither(): void
    {
        $this->given('MERCURE_JWT_SECRET', '');
        $this->given('MERCURE_PUBLIC_URL', 'http://localhost:7781/.well-known/mercure');
        $this->bootTheDashboard();

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'board.example.test']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('main.content > .conn:not([hidden])'));
    }

    // The bundle compares the hub's name as written, not its ASCII form, so a page on the punycode sibling of a hub with non-ASCII letters gets no cookie.
    public function testAPageOnThePunycodeSiblingOfAHubWithNonAsciiLettersSaysInWordsThatTheHostsDiffer(): void
    {
        $this->given('DASHBOARD_HOSTS', 'board.xn--bcher-kva.test');
        $this->given('MERCURE_PUBLIC_URL', 'http://hub.bücher.test:7781/.well-known/mercure');
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->bootTheDashboard();

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'board.xn--bcher-kva.test']);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        self::assertStringContainsString('sends it to a hub at hub.bücher.test:7781, on another host name', $page->filter('main.content > .conn:not([hidden])')->text());
    }

    public function testAPageWithAHubWrittenInCapitalsOnItsSiblingNameSubscribesThere(): void
    {
        $this->given('MERCURE_PUBLIC_URL', 'http://HUB.EXAMPLE.TEST/.well-known/mercure');
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->bootTheDashboard();

        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => 'board.example.test']);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(0, $page->filter('main.content > .conn:not([hidden])'));
    }

    #[Override]
    protected function setUp(): void
    {
        $this->given('DASHBOARD_HOSTS', 'board.example.test');
        $this->given('MERCURE_PUBLIC_URL', 'http://hub.example.test/.well-known/mercure');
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
        // Only the value from before the test is kept, so a test that changes a setup value still gets the original back.
        if (!array_key_exists($name, $this->before)) {
            $this->before[$name] = $_SERVER[$name] ?? null;
        }
        $_SERVER[$name] = $_ENV[$name] = $value;
    }

    // Booted by each test, because the signing key each one sets is read when the kernel starts.
    private function bootTheDashboard(): void
    {
        parent::setUp();
        $this->givenTheDownloadedScriptsExist();
    }
}
