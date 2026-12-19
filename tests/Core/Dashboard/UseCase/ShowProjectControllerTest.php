<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use Intakt\Core\Dashboard\UseCase\ShowProject\ShowProjectController;
use Intakt\Core\Lanes\Contract\OpenPullRequestCounts;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingBoard;
use Intakt\Core\Merge\Contract\LandingHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;

// The test environment has no hub key, so the page without live updates is the one under test here; the pushed update is in ProjectDetailLiveUpdatesTest.
#[CoversClass(ShowProjectController::class)]
#[CoversClass(ProjectPaths::class)]
#[UsesClass(LivePageRendering::class)]
#[UsesClass(ProjectCards::class)]
#[UsesClass(ProjectCard::class)]
#[UsesClass(LedgerOpenPullRequestCounts::class)]
#[UsesClass(OpenPullRequests::class)]
#[UsesClass(BuildSlots::class)]
#[UsesClass(StoredLandingBoards::class)]
#[UsesClass(LandingSlots::class)]
#[UsesClass(LandingBoard::class)]
#[UsesClass(LandingHead::class)]
#[UsesClass(LandingSlot::class)]
#[UsesClass(ReadyHead::class)]
final class ShowProjectControllerTest extends DashboardPageTestCase
{
    private ?Connection $slotsConnection = null;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function linkedNames(): iterable
    {
        yield 'an ordinary name' => ['alpha', '/projects/alpha'];
        yield 'a name with a slash' => ['owner/repo', '/projects/owner/repo'];
        yield 'the name of a fixed page' => ['new', '/projects/new/overview'];
        yield 'a name ending like the overview address' => ['alpha/overview', '/projects/alpha/overview/overview'];
    }

    public function testTheSpecifiedPathOpensAnOrdinaryProject(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertResponseIsSuccessful();
        self::assertSame('alpha', $page->filter('h1')->text());
    }

    public function testTheProjectPageCountsTheRoundsOfThatProjectOnly(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->startRound('round-2', 'alpha');
        $this->ledger->judgeRound('round-2');
        $this->ledger->startRound('round-3', 'beta');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertResponseIsSuccessful();
        self::assertSame('1', $page->filter('.psum dl.kv dt:contains("Running") + dd')->text());
        self::assertSame('1', $page->filter('.psum dl.kv dt:contains("Checked") + dd')->text());
    }

    public function testTheProjectPageShowsTheLandingHolderAndTheHeadsWaitingToLandOldestFirst(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->landing->open('alpha');
        $this->landing->queue(new ReadyHead('alpha', '7', str_repeat('a', 40), new DateTimeImmutable('2026-10-28 11:40:00')));
        $this->landing->queue(new ReadyHead('alpha', '9', str_repeat('c', 40), new DateTimeImmutable('2026-10-28 11:45:00')));
        $this->landing->queue(new ReadyHead('alpha', '8', str_repeat('b', 40), new DateTimeImmutable('2026-10-28 11:42:00')));
        $this->landing->take(new ReadyHead('alpha', '7', str_repeat('a', 40), new DateTimeImmutable('2026-10-28 11:40:00')), new DateTimeImmutable('2026-10-28 11:50:00'));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('Landing: #7 at aaaaaaaaaaaa, since 11:50 UTC; waiting to land: #8, #9', $page->filter('.psum p.landing')->text());
    }

    public function testTheProjectPageSaysNothingLandsWhenTheSlotIsFree(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('Landing: nothing', $page->filter('.psum p.landing')->text());
    }

    public function testAnUnknownProjectAnswersNotFound(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $this->browser->request('GET', '/projects/missing');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheProjectPageLeadsBackToTheProjectsList(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $crumbs = $this->browser->request('GET', '/projects/alpha')->filter('nav.crumbs li');

        self::assertSame('Projects', trim($crumbs->first()->text()));
        self::assertSame('/projects', $crumbs->first()->filter('a')->attr('href'));
        self::assertSame('page', $crumbs->last()->filter('[aria-current]')->attr('aria-current'));
    }

    public function testALongProjectNameIsShownInFullOnTheProjectPage(): void
    {
        $name = str_repeat('a-very-long-project-name-', 6);
        $this->ledger->startRound('round-1', $name);

        $page = $this->browser->request('GET', '/projects/'.rawurlencode($name));

        self::assertSame($name, $page->filter('h1')->text());
    }

    public function testAProjectNameWithASlashHasAPage(): void
    {
        $this->ledger->startRound('round-1', 'owner/repo');

        $page = $this->browser->request('GET', '/projects/owner/repo');

        self::assertResponseIsSuccessful();
        self::assertSame('owner/repo', $page->filter('h1')->text());
    }

    #[DataProvider('linkedNames')]
    public function testTheListLinksEachProjectToTheAddressThatOpensIt(string $name, string $address): void
    {
        $this->ledger->startRound('round-1', $name);
        $this->browser->disableReboot();
        $link = $this->browser->request('GET', '/projects')->filter('[data-project="'.$name.'"] a:contains("Open project page")')->attr('href');

        $page = $this->browser->request('GET', (string) $link);

        self::assertSame($address, $link);
        self::assertResponseIsSuccessful();
        self::assertSame($name, $page->filter('h1')->text());
    }

    public function testTheProjectPageSaysInOneLineHowManyPullRequestsAreOpenAgainstTheLimit(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":1,"limit":1,"held":true}', 'alpha'));
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, $this->slotsOnMemory(), new NullLogger(), ['alpha' => 1], 1));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('1 of 1 open pull requests: new tasks wait', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageSaysExpiringRoomLetANewTaskStartPastTheLimitWhileThatBuildRuns(): void
    {
        $this->countHeld(1);
        $this->buildOnExpiringRoom('alpha');

        self::assertSame('1 of 1 open pull requests: new tasks wait, expiring room let a new task start past the limit', $this->openPullsLine());
    }

    public function testTheLiftNoticeStaysAfterALaterWalkThatStartsNothingPastTheLimit(): void
    {
        $this->countHeld(1);
        $this->buildOnExpiringRoom('alpha');
        $this->countHeld(1);

        self::assertSame('1 of 1 open pull requests: new tasks wait, expiring room let a new task start past the limit', $this->openPullsLine());
    }

    public function testTheLiftNoticeGoesWhenTheBuildThatStartedOnExpiringRoomEnds(): void
    {
        $this->countHeld(1);
        $slots = $this->buildOnExpiringRoom('alpha');
        $slots->release(1, 'alpha', 7);

        self::assertSame('1 of 1 open pull requests: new tasks wait', $this->openPullsLine());
    }

    public function testTheLiftNoticeGoesWhenANewerCountIsBelowTheLimit(): void
    {
        $this->countHeld(1);
        $this->buildOnExpiringRoom('alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":0,"limit":1,"held":false}', 'alpha'));

        self::assertSame('0 of 1 open pull requests', $this->openPullsLine());
    }

    public function testABuildOnExpiringRoomForAnotherProjectShowsNoNoticeOnThisProjectsPage(): void
    {
        $this->countHeld(1);
        $this->buildOnExpiringRoom('beta');

        self::assertSame('1 of 1 open pull requests: new tasks wait', $this->openPullsLine());
    }

    public function testTheProjectPageSaysTheOpenPullRequestsAreNotCountedBeforeAFillCountedThem(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('Open pull requests not counted yet, limit 1', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageSaysHowManyPullRequestsAreOpenWhenTheLimitIsOff(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":5,"limit":0,"held":false}', 'alpha'));
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, $this->slotsOnMemory(), new NullLogger(), ['alpha' => 0], 1));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('5 open pull requests, no limit', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageSaysNoLimitBeforeAFillCountedTheOpenPullRequests(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, $this->slotsOnMemory(), new NullLogger(), ['alpha' => 0], 1));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('Open pull requests not counted yet, no limit', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageListsTheTiersOfTheProject(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertGreaterThan(0, $page->filter('ul.tiers li')->count());
    }

    public function testTheAddProjectPageIsNotTakenForAProjectNamedNew(): void
    {
        $this->ledger->startRound('round-1', 'new');

        $page = $this->browser->request('GET', '/projects/new');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-project]'));
    }

    public function testTheProjectPageRendersWhenTheHubCannotAuthorizeAListener(): void
    {
        $this->ledger->startRound('round-1', 'alpha');

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('turbo-mercure-stream-source'));
        self::assertCount(1, $page->filter('[data-project="alpha"]'));
    }

    private function countHeld(int $open): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, sprintf('{"project":"alpha","open":%d,"limit":1,"held":true}', $open), 'alpha'));
    }

    private function buildOnExpiringRoom(string $project): BuildSlots
    {
        $slots = $this->slotsOnMemory();
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, $slots, new NullLogger(), ['alpha' => 1, 'beta' => 1], 1));
        $slots->open(1);
        $this->slotsDatabase()->insert('lane_task', ['id' => 70, 'project' => $project, 'task' => 7]);
        $this->slotsDatabase()->executeStatement('UPDATE build_slot SET task = 70, project = ?, branch = ? WHERE number = 1', [$project, 'intakt/7']);
        $slots->markStartedOnExpiringRoom(1);

        return $slots;
    }

    private function openPullsLine(): string
    {
        return $this->browser->request('GET', '/projects/alpha')->filter('.psum p.open-pulls')->text();
    }

    private function slotsOnMemory(): BuildSlots
    {
        return new BuildSlots($this->slotsDatabase());
    }

    // The page tests create no schema, so the slots live in a database of their own with the two tables the count and the release read.
    private function slotsDatabase(): Connection
    {
        if (!$this->slotsConnection instanceof Connection) {
            $this->slotsConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
            $this->slotsConnection->executeStatement('CREATE TABLE build_slot (number INTEGER PRIMARY KEY, task INTEGER, project TEXT, branch TEXT, on_expiring_room BOOLEAN NOT NULL DEFAULT 0, past_review_cap_start BLOB, past_review_cap_older_starts INTEGER, claimed_at INTEGER)');
            $this->slotsConnection->executeStatement('CREATE TABLE lane_task (id INTEGER PRIMARY KEY, project TEXT, task INTEGER)');
        }

        return $this->slotsConnection;
    }
}
