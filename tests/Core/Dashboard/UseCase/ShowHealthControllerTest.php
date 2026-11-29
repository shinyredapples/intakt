<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Dashboard\Domain\PieceState;
use Intakt\Core\Dashboard\Infrastructure\HealthReading;
use Intakt\Core\Dashboard\Infrastructure\HealthSince;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\RememberedForgeVerdict;
use Intakt\Core\Dashboard\UseCase\ListProjects\ListProjectsController;
use Intakt\Core\Dashboard\UseCase\ShowHealth\ShowHealthController;
use Intakt\Core\Server\Contract\EndpointDown;
use Intakt\Core\Server\Contract\HubHealth;
use Intakt\Core\Server\Contract\ServerMetrics;
use Intakt\Core\Server\Contract\ServerReading;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnection;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnectionVerdict;
use Intakt\Tests\Core\Server\RecordedAdminApi;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ShowHealthController::class)]
#[CoversClass(HealthReading::class)]
#[CoversClass(HealthSince::class)]
#[UsesClass(Health::class)]
#[UsesClass(HealthPiece::class)]
#[UsesClass(PieceState::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ListProjectsController::class)]
#[UsesClass(RememberedForgeVerdict::class)]
#[UsesClass(ForgeConnectionVerdict::class)]
final class ShowHealthControllerTest extends DashboardPageTestCase
{
    /** @var list<string> */
    private array $loginless = [];

    private ForgeConnectionVerdict $forge;

    public function testTheHealthPageListsWorkingPiecesWithoutAnyBrokenOne(): void
    {
        $page = $this->browser->request('GET', '/projects/health');

        self::assertResponseIsSuccessful();
        self::assertSame(['Worker threads', 'Server metrics', 'Hub', 'Forge'], $this->namesIn($page));
        self::assertStringContainsString('0 broken. 5 working. 1 idle.', $page->filter('.health-sum')->text());
        self::assertCount(0, $page->filter('.hrow.broken'));
    }

    public function testAnUnhealthyHubShowsAsAFailingPieceWithItsCauseAndSinceWhen(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $hub = $this->browser->request('GET', '/projects/health')->filter('.hrow.broken');

        self::assertCount(1, $hub);
        self::assertStringContainsString('Hub', $hub->filter('h2')->text());
        self::assertStringContainsString('the hub reports unhealthy', $hub->text());
        self::assertStringContainsString('First seen failing 28 Oct 12:00 UTC', $hub->text());
    }

    public function testAPieceThatWorksAgainForgetsItsSinceSoTheNextFailureStartsANewClock(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();
        $this->browser->request('GET', '/projects/health');
        $this->server = new RecordedAdminApi()->status();
        $this->browser->request('GET', '/projects/health');
        self::clockAt('2026-10-28T15:30:00+00:00');
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $page = $this->browser->request('GET', '/projects/health');

        self::assertStringContainsString('First seen failing 28 Oct 15:30 UTC', $page->filter('.hrow.broken')->text());
    }

    public function testARefusedAdminApiAddressShowsThreeFailingPiecesInsteadOfAnErrorPage(): void
    {
        $this->server = new RecordedAdminApi()->status('https://admin.example:2019');

        $page = $this->browser->request('GET', '/projects/health');

        self::assertResponseIsSuccessful();
        self::assertSame(3, $page->filter('.hrow.broken')->count());
        self::assertStringContainsString('must be plain http on localhost', $page->filter('.hrow.broken')->first()->text());
    }

    public function testAnAccountWithoutACodexLoginShowsAsFailingWithItsReason(): void
    {
        $this->loginless = ['work'];

        $page = $this->browser->request('GET', '/projects/health');

        $row = $page->filter('.hrow.broken');
        self::assertCount(1, $row);
        self::assertStringContainsString('Account login: work', $row->text());
        self::assertStringContainsString('no usable Codex login', $row->text());
        self::assertStringContainsString('var/codex/logins/work/auth.json', $row->text());
        self::assertStringContainsString('Account login: home', $page->filter('#health-pieces')->text());
        self::assertCount(1, $page->filter('.hrow.broken'));
    }

    public function testTheSubTabShowsHowManyPiecesAreBrokenOnBothPages(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->loginless = ['work'];
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $health = $this->browser->request('GET', '/projects/health');
        $projects = $this->browser->request('GET', '/projects');

        self::assertSame('Health 2 broken', $health->filter('.subtabs a[aria-current=page]')->text());
        self::assertSame('Health 2 broken', $projects->filter('.subtabs a:not([aria-current])')->text());
    }

    public function testACauseCarryingACredentialIsShownRedacted(): void
    {
        $token = 'ghp_'.str_repeat('a1', 18);
        $status = self::createStub(ServerStatus::class);
        $status->method('read')->willReturn(new ServerReading(new EndpointDown('refused for token '.$token), new ServerMetrics(0, 0), HubHealth::Healthy));
        $this->server = $status;

        $this->browser->request('GET', '/projects/health');

        self::assertStringContainsString('refused for token [redacted]', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString($token, (string) $this->browser->getResponse()->getContent());
    }

    public function testAFailingForgeShowsItsProblemAndFix(): void
    {
        $this->forge = ForgeConnectionVerdict::failed('GITHUB_APP_ID is not a number', 'set GITHUB_APP_ID');

        $row = $this->browser->request('GET', '/projects/health')->filter('.hrow.broken');

        self::assertStringContainsString('GITHUB_APP_ID is not a number', $row->text());
        self::assertStringContainsString('set GITHUB_APP_ID', $row->text());
    }

    public function testTheHealthAddressReachesTheHealthPageNotAProjectNamedHealth(): void
    {
        $page = $this->browser->request('GET', '/projects/health');

        self::assertSelectorTextContains('.subtabs a[aria-current=page]', 'Health');
        self::assertCount(1, $page->filter('#health-pieces'));
    }

    public function testTheHealthPageRendersItsPiecesWithoutLiveUpdatesWhenNoHubIsConfigured(): void
    {
        $page = $this->browser->request('GET', '/projects/health');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(6, $page->filter('.hrow'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->forge = ForgeConnectionVerdict::withoutAnApp();
        $this->browser->disableReboot();
        $accounts = self::createStub(ListedAccounts::class);
        $accounts->method('of')->willReturnCallback(static fn (Provider $provider): array => Provider::Codex === $provider ? [new Account($provider, 'work'), new Account($provider, 'home')] : []);
        $logins = self::createStub(CodexLoginState::class);
        $logins->method('hasLogin')->willReturnCallback(fn (string $account): bool => !in_array($account, $this->loginless, true));
        self::getContainer()->set(ListedAccounts::class, $accounts);
        self::getContainer()->set(CodexLoginState::class, $logins);
        $forge = self::createStub(ForgeConnection::class);
        $forge->method('run')->willReturnCallback(fn (): ForgeConnectionVerdict => $this->forge);
        self::getContainer()->set(ForgeConnection::class, $forge);
    }

    /**
     * @return list<string>
     */
    private function namesIn(Crawler $page): array
    {
        return array_values(array_filter($page->filter('.hrow h2')->each(static fn (Crawler $name): string => trim(str_replace('broken', '', $name->text()))), static fn (string $name): bool => !str_starts_with($name, 'Account login')));
    }
}
