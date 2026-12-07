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

#[CoversClass(LivePageRendering::class)]
#[UsesClass(DashboardHost::class)]
#[UsesClass(RefuseForeignHost::class)]
#[UsesClass(ListProjectsController::class)]
final class LiveUpdatesOnTheDefaultAddressTest extends DashboardPageTestCase
{
    use DownloadedScriptStandIns;

    // The image's DASHBOARD_PORT (Dockerfile), because the default install is opened on http://localhost:7781 and must never meet the mismatch words there.
    private const string DEFAULT_ADDRESS = 'localhost:7781';

    /** @var array<string, mixed> */
    private array $before = [];

    public function testAPageOnTheDefaultAddressSubscribesAtAHubOnTheSameHostAndPort(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => self::DEFAULT_ADDRESS]);

        self::assertResponseIsSuccessful();
        $hub = parse_url((string) $page->filter('turbo-mercure-stream-source')->attr('src'));
        self::assertIsArray($hub);
        self::assertSame(self::DEFAULT_ADDRESS, ($hub['host'] ?? '').':'.($hub['port'] ?? ''));
    }

    public function testAPageOnTheDefaultAddressCarriesTheMismatchWordsHidden(): void
    {
        $page = $this->browser->request('GET', '/projects', server: ['HTTP_HOST' => self::DEFAULT_ADDRESS]);

        self::assertSame('', $page->filter('.conn [data-connection-target="mismatch"]')->attr('hidden'));
    }

    #[Override]
    protected function setUp(): void
    {
        // A fresh random key, because a committed one would be a secret; the page only signs a listener's token with it.
        $this->given('MERCURE_JWT_SECRET', bin2hex(random_bytes(16)));
        $this->given('DASHBOARD_PORT', '7781');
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
