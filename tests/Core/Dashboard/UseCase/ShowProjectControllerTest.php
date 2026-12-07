<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Domain\ProjectCard;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use Intakt\Core\Dashboard\UseCase\ShowProject\ShowProjectController;
use Intakt\Core\Lanes\Contract\OpenPullRequestCounts;
use Intakt\Core\Lanes\Contract\OpenPullRequests;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\BuildsOnExpiringRoom;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LedgerOpenPullRequestCounts;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Tests\Application\EmptyDatabase;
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
#[UsesClass(BuildsOnExpiringRoom::class)]
#[UsesClass(Branch::class)]
final class ShowProjectControllerTest extends DashboardPageTestCase
{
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
        $this->buildSlots();

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('1 of 1 open pull requests: new tasks wait', $page->filter('.psum p.open-pulls')->text());
    }

    // A walk that counted before that build started may record its count after the start, so the slot the build holds keeps the notice.
    public function testTheProjectPageKeepsTheExpiringRoomNoticeWhileThatBuildRunsAfterANewerCountWithoutIt(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":1,"limit":1,"held":true}', 'alpha'));
        $slots = $this->buildSlots();
        $slots->open(2);
        $slots->claim(2, Branch::of('alpha', 7, null), 7);
        $slots->markStartedOnExpiringRoom(2);

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('1 of 1 open pull requests: expiring room started a new task past the limit', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageSaysInTheSameLineWhenExpiringRoomStartedANewTaskPastTheLimit(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        $this->ledger->append(new LedgerEvent(LedgerEventKind::HeadsInFlightCounted, '{"project":"alpha","open":1,"limit":1,"held":true,"started_on_expiring_room":true}', 'alpha'));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('1 of 1 open pull requests: expiring room started a new task past the limit', $page->filter('.psum p.open-pulls')->text());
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
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, new NullLogger(), ['alpha' => 0], 1, $this->buildSlots()));

        $page = $this->browser->request('GET', '/projects/alpha');

        self::assertSame('5 open pull requests, no limit', $page->filter('.psum p.open-pulls')->text());
    }

    public function testTheProjectPageSaysNoLimitBeforeAFillCountedTheOpenPullRequests(): void
    {
        $this->ledger->startRound('round-1', 'alpha');
        self::getContainer()->set(OpenPullRequestCounts::class, new LedgerOpenPullRequestCounts($this->ledger, new NullLogger(), ['alpha' => 0], 1, $this->buildSlots()));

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

    // Only the open pull request line reads the database, for the slots a build on expiring room holds, so only its tests create the schema.
    private function buildSlots(): BuildSlots
    {
        EmptyDatabase::rowsIn(self::getContainer());

        return new BuildSlots(self::getContainer()->get('doctrine.dbal.default_connection'));
    }
}
