<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Dashboard\Domain\PieceState;
use Intakt\Core\Dashboard\Infrastructure\AccountLoginPieces;
use Intakt\Core\Dashboard\Infrastructure\HealthObservations;
use Intakt\Core\Dashboard\Infrastructure\HealthReading;
use Intakt\Core\Dashboard\Infrastructure\HealthSince;
use Intakt\Core\Dashboard\Infrastructure\HealthWorkerUpdates;
use Intakt\Core\Dashboard\Infrastructure\LiveHealth;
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
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Cache\CacheItemPoolInterface;
use stdClass;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

#[CoversClass(ShowHealthController::class)]
#[CoversClass(HealthReading::class)]
#[CoversClass(HealthSince::class)]
#[CoversClass(AccountLoginPieces::class)]
#[CoversClass(HealthPiece::class)]
#[CoversClass(HealthObservations::class)]
#[UsesClass(Health::class)]
#[UsesClass(PieceState::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ListProjectsController::class)]
#[UsesClass(RememberedForgeVerdict::class)]
#[UsesClass(ForgeConnectionVerdict::class)]
#[UsesClass(LiveHealth::class)]
#[UsesClass(HealthWorkerUpdates::class)]
final class ShowHealthControllerTest extends DashboardPageTestCase
{
    /** @var list<string> */
    private array $loginless = [];

    private ForgeConnectionVerdict $forge;

    private bool $forgeRefusesChecks = false;

    public function testTheHealthPageListsWorkingPiecesWithoutAnyBrokenOne(): void
    {
        $page = $this->browser->request('GET', '/projects/health');

        self::assertResponseIsSuccessful();
        self::assertSame(['Worker threads', 'Server metrics', 'Hub', 'Forge'], $this->namesIn($page));
        self::assertStringContainsString('0 broken. 3 working. 3 idle.', $page->filter('.health-sum')->text());
        self::assertCount(0, $page->filter('.hrow.broken'));
    }

    public function testAKeptLoginNoCallRefusedIsNotClaimedToWork(): void
    {
        $row = $this->rowOf($this->browser->request('GET', '/projects/health'), 'Account login: work');

        self::assertCount(1, $row->filter('.dot.idle'));
        self::assertStringNotContainsString('Signed in', $row->text());
        self::assertStringContainsString('bin/console intakt:codex:probe work proves it with one call', $row->text());
    }

    public function testALoginTheVendorRefusedOnItsLastCallShowsAsBroken(): void
    {
        $cooldowns = self::getContainer()->get(AccountCooldowns::class);
        self::assertInstanceOf(AccountCooldowns::class, $cooldowns);
        $cooldowns->coolDownRejected(new Account(Provider::Codex, 'work'));

        $row = $this->browser->request('GET', '/projects/health')->filter('.hrow.broken');

        self::assertCount(1, $row);
        self::assertStringContainsString('Account login: work', $row->text());
        self::assertStringContainsString('The vendor refused this login on its last call.', $row->text());
        self::assertStringContainsString('Sign in again and copy the new auth.json to var/codex/logins/work/auth.json.', $row->text());
    }

    // Idle, because Health mirrors the state the AI module routes by: once the cooldown ends the module calls the login again, and a new refusal marks it broken again.
    public function testALoginWhoseRefusalCooldownEndedReadsAsKeptAndNotWaitingOutARefusal(): void
    {
        $cooldowns = self::getContainer()->get(AccountCooldowns::class);
        self::assertInstanceOf(AccountCooldowns::class, $cooldowns);
        $account = new Account(Provider::Codex, 'work');
        $cooldowns->coolDownRejected($account);
        $pool = self::getContainer()->get(AiServices::ACCOUNT_COOLDOWNS);
        self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
        $pool->deleteItem('account-cooldown-rejected-'.$account->key());

        $page = $this->browser->request('GET', '/projects/health');

        self::assertCount(0, $page->filter('.hrow.broken'));
        self::assertStringContainsString('A login is kept and is not waiting out a refusal.', $this->rowOf($page, 'Account login: work')->text());
    }

    public function testABrokenServerPieceLinksToItsFiguresOnTheBoard(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $link = $this->browser->request('GET', '/projects/health')->filter('.hrow.broken .hrow-actions a');

        self::assertCount(1, $link);
        self::assertSame('/?board=1#infrastructure', $link->attr('href'));
        self::assertSame('See it on the board', $link->text());
    }

    // A phone opens Waiting on you or its newest review instead of the board, unless the link asks for the board.
    public function testTheBoardLinkOpensTheBoardOnAPhoneToo(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();
        $href = (string) $this->browser->request('GET', '/projects/health')->filter('.hrow.broken .hrow-actions a')->attr('href');

        $this->browser->request('GET', $href, server: ['HTTP_SEC_CH_UA_MOBILE' => '?1']);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#infrastructure');
    }

    public function testTheProjectsPageShowsTheLastKeptBrokenCountWithoutReadingTheServerOrCheckingTheForge(): void
    {
        $this->loginless = ['work'];
        $this->afterASchedulerMessage();
        $this->forgetTheForgeVerdict();
        $this->forgeRefusesChecks = true;
        $this->server = self::createStub(ServerStatus::class);
        $this->server->method('read')->willThrowException(new LogicException('The Projects page read the server.'));

        $projects = $this->browser->request('GET', '/projects');

        self::assertResponseIsSuccessful();
        self::assertSame('Health 1 broken', $projects->filter('.subtabs a:not([aria-current])')->text());
    }

    public function testTheProjectsPageShowsNoBrokenCountBeforeAnyObservation(): void
    {
        $this->loginless = ['work'];

        $projects = $this->browser->request('GET', '/projects');

        self::assertSame('Health', $projects->filter('.subtabs a:not([aria-current])')->text());
    }

    // Only the scheduler's push keeps the badge, under its lock, so a Health page load can never overwrite a newer count.
    public function testReadingTheHealthLeavesTheProjectsBadgeToTheSchedulersPush(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $broken = $this->reading()->now()->brokenCount();

        self::assertSame([1, 0], [$broken, $this->observations()->lastBrokenCount()]);
    }

    public function testTheSchedulersPushKeepsTheBrokenCountForTheProjectsBadge(): void
    {
        $this->server = new RecordedAdminApi()->answering('/mercure/health/ready', '{"status":"down"}', 503)->status();

        $this->afterASchedulerMessage();

        self::assertSame(1, $this->observations()->lastBrokenCount());
    }

    public function testABrokenLoginHasNoBoardLinkBecauseTheBoardDoesNotShowLogins(): void
    {
        $this->loginless = ['work'];

        $page = $this->browser->request('GET', '/projects/health');

        self::assertCount(1, $page->filter('.hrow.broken'));
        self::assertCount(0, $page->filter('.hrow-actions'));
    }

    public function testAForgeFixCarryingACredentialIsShownRedacted(): void
    {
        $token = 'ghp_'.str_repeat('a1', 18);
        $this->forge = ForgeConnectionVerdict::failed('bad '.$token, 'retry with '.$token);

        $row = $this->browser->request('GET', '/projects/health')->filter('.hrow.broken');

        self::assertStringContainsString('retry with [redacted]', $row->text());
        self::assertStringNotContainsString($token, (string) $this->browser->getResponse()->getContent());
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

        // Before any request, because the kernel resets the in-memory pools before each later one.
        $this->afterASchedulerMessage();
        $projects = $this->browser->request('GET', '/projects');
        $health = $this->browser->request('GET', '/projects/health');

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

    public function testAForgeCheckStillRunningInAnotherLoadKeepsTheForgesFirstFailureTime(): void
    {
        $this->forge = ForgeConnectionVerdict::failed('GitHub answers 503', 'wait for GitHub');
        $this->forgeOf($this->reading()->now());
        $this->forgetTheForgeVerdict();
        $check = $this->locks()->createLock('dashboard.forge-verdict');
        $check->acquire();
        self::clockAt('2026-10-28T12:05:00+00:00');

        $checking = $this->forgeOf($this->reading()->now());
        $check->release();
        $this->forgetTheForgeVerdict();
        $again = $this->forgeOf($this->reading()->now());

        self::assertSame([PieceState::Idle, 'Checking now.'], [$checking->state, $checking->detail]);
        self::assertSame('12:00', $again->since?->format('H:i'));
    }

    public function testTheHealthAddressReachesTheHealthPageNotAProjectNamedHealth(): void
    {
        $this->ledger->startRound('round-1', 'health');

        $page = $this->browser->request('GET', '/projects/health');

        self::assertSelectorTextContains('.subtabs a[aria-current=page]', 'Health');
        self::assertCount(1, $page->filter('#health-pieces'));
        // No breadcrumb, because the project page of the round's project would show one.
        self::assertCount(0, $page->filter('nav.crumbs'));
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
        $forge->method('run')->willReturnCallback(fn (): ForgeConnectionVerdict => $this->forgeRefusesChecks ? throw new LogicException('The forge was checked.') : $this->forge);
        self::getContainer()->set(ForgeConnection::class, $forge);
    }

    // Read without a request, because the kernel resets the test's in-memory pools before each request after the first.
    private function reading(): HealthReading
    {
        $reading = self::getContainer()->get(HealthReading::class);
        self::assertInstanceOf(HealthReading::class, $reading);

        return $reading;
    }

    private function afterASchedulerMessage(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch(new WorkerMessageHandledEvent(new Envelope(new stdClass()), 'scheduler_watcher'));
    }

    private function observations(): HealthObservations
    {
        $observations = self::getContainer()->get(HealthObservations::class);
        self::assertInstanceOf(HealthObservations::class, $observations);

        return $observations;
    }

    private function forgeOf(Health $health): HealthPiece
    {
        $forge = array_find($health->pieces, static fn (HealthPiece $piece): bool => 'Forge' === $piece->name);
        self::assertInstanceOf(HealthPiece::class, $forge);

        return $forge;
    }

    private function forgetTheForgeVerdict(): void
    {
        $verdicts = self::getContainer()->get(DashboardServices::FORGE_VERDICTS);
        self::assertInstanceOf(CacheItemPoolInterface::class, $verdicts);
        $verdicts->deleteItem('forge-connection');
    }

    private function locks(): LockFactory
    {
        $locks = self::getContainer()->get(LockFactory::class);
        self::assertInstanceOf(LockFactory::class, $locks);

        return $locks;
    }

    private function rowOf(Crawler $page, string $name): Crawler
    {
        return $page->filter('.hrow')->reduce(static fn (Crawler $row): bool => str_starts_with($row->filter('h2')->text(), $name));
    }

    /**
     * @return list<string>
     */
    private function namesIn(Crawler $page): array
    {
        return array_values(array_filter($page->filter('.hrow h2')->each(static fn (Crawler $name): string => trim(str_replace('broken', '', $name->text()))), static fn (string $name): bool => !str_starts_with($name, 'Account login')));
    }
}
