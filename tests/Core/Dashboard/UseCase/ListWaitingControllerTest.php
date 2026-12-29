<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\EndedOutageNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Budget\Contract\OwnerNoticesOfTheDay;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\Character;
use Intakt\Core\Dashboard\Domain\Elapsed;
use Intakt\Core\Dashboard\Domain\HandledLine;
use Intakt\Core\Dashboard\Domain\MeanwhileLine;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Intakt\Core\Dashboard\Infrastructure\FilterProjects;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviews;
use Intakt\Core\Dashboard\Infrastructure\WaitingPageReading;
use Intakt\Core\Dashboard\UseCase\ListWaiting\ListWaitingController;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\HeldBy;
use Intakt\Core\Maintainer\Infrastructure\LedgerAdvisoryAlerts;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\DomCrawler\Crawler;

#[CoversClass(ListWaitingController::class)]
#[UsesClass(WaitingItem::class)]
#[UsesClass(Character::class)]
#[UsesClass(OutageNotice::class)]
#[UsesClass(DrainNotice::class)]
#[UsesClass(Account::class)]
#[UsesClass(FilterProjects::class)]
#[UsesClass(LedgerReviews::class)]
#[UsesClass(LedgerReviewPages::class)]
#[UsesClass(WaitingPageReading::class)]
#[UsesClass(WaitingPage::class)]
#[UsesClass(Board::class)]
#[UsesClass(MeanwhileLine::class)]
#[UsesClass(HandledLine::class)]
#[UsesClass(Elapsed::class)]
#[UsesClass(EndedOutageNotice::class)]
#[UsesClass(OwnerNoticesOfTheDay::class)]
#[UsesClass(AdvisoryAlert::class)]
#[UsesClass(LedgerAdvisoryAlerts::class)]
final class ListWaitingControllerTest extends DashboardPageTestCase
{
    public function testTheWaitingPageListsEachOwnerNoticeWithItsRoleLeadMetaConsequenceAndOneTap(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertResponseIsSuccessful();
        $item = $page->filter('.wait-item');
        self::assertCount(1, $item);
        self::assertStringContainsString('images/roles/maintainer-light-96', (string) $item->filter('img.character-light')->attr('src'));
        self::assertSame('No usage of account claude_code.main has been read since 2026-11-02 08:00 UTC', $item->filter('h2.wait-lead')->text());
        self::assertSame('Maintainer', $item->filter('.meta span')->first()->text());
        self::assertSame('', (string) $item->filter('img.character-light')->attr('alt'));
        self::assertStringContainsString('All projects', $item->filter('.meta')->text());
        self::assertStringContainsString('Waiting', $item->filter('.meta')->text());
        self::assertStringContainsString('at most one call at a time', $item->filter('.conseq')->text());
        self::assertSame('Open the provider\'s status page', $item->filter('a.wait-act.primary b')->text());
        self::assertSame('Shows whether the provider reports trouble. This card leaves when readings return.', $item->filter('a.wait-act.primary small')->text());
    }

    public function testALongDrainIsAnAllProjectsCardOfTheMaintainerCountedOnTheYouItem(): void
    {
        $this->noticesAre(new DrainNotice(new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T14:00:00+00:00'), new DateTimeImmutable('2026-11-02T10:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        $item = $page->filter('.wait-item');
        self::assertCount(1, $item);
        self::assertSame('A drain has held new builds since 2026-11-02 08:00 UTC, more than two hours', $item->filter('h2.wait-lead')->text());
        self::assertSame('Maintainer', $item->filter('.meta span')->first()->text());
        self::assertStringContainsString('All projects', $item->filter('.meta')->text());
        self::assertStringContainsString('No free build slot takes a task until the drain ends at 2026-11-02 14:00 UTC; builds already running finish, and so do review rounds already started. Once a deploy finds the install idle, it holds new review rounds back until the drain is lifted, by that deploy or by intakt:undrain.', $item->filter('.conseq')->text());
        self::assertSame(['See the queue on the board', '/?board=1'], [$item->filter('a.wait-act.primary b')->text(), $item->filter('a.wait-act.primary')->attr('href')]);
        self::assertSame('Shows the build queue, which waits while the drain lasts. This card leaves when the drain ends.', $item->filter('a.wait-act.primary small')->text());
        self::assertSame('1', $page->filter('.rail a.nav[data-k="waiting"] .count')->text());
    }

    public function testALongDrainWithoutAnEndOfItsOwnSaysWhatLiftsIt(): void
    {
        $this->noticesAre(new DrainNotice(new DateTimeImmutable('2026-11-02T08:00:00+00:00'), null, new DateTimeImmutable('2026-11-02T10:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertStringContainsString('No free build slot takes a task until the drain is lifted, by the deploy that placed it or by intakt:undrain; builds already running finish', $page->filter('.wait-item .conseq')->text());
    }

    // No disclosure and no command to copy, because an overview page leads to one tap and details live on their own page (UX2).
    public function testAWaitingCardOffersNoCopyButtonNoCommandAndNoWhyDisclosure(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertCount(0, $page->filter('main details, main summary'));
        self::assertStringContainsString('Maintainer', $page->filter('.wait-item')->text());
        self::assertCount(0, $page->filter('main [data-copy], main code'));
        self::assertStringNotContainsString('bin/console', $page->filter('main')->text());
    }

    // Once per page, because the octopus is the conductor and the cards show the role that waits (UX2).
    public function testTheWaitingOctopusAppearsOnceAboveTheCountOfThingsThatNeedYou(): void
    {
        $this->noticesAre(
            $this->notice('first', new DateTimeImmutable('2026-11-01T08:00:00+00:00'), new DateTimeImmutable('2026-11-01T11:00:00+00:00')),
            $this->notice('second', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')),
        );

        $page = $this->browser->request('GET', '/waiting');

        self::assertCount(1, $page->filter('main img.character-light[src*="octopus-"]'));
        self::assertCount(1, $page->filter('.wait-hero img.character-light[src*="octopus-waiting"]'));
        self::assertSame('2 things need you', $page->filter('.wait-hero h1')->text());
        self::assertSame('Waiting on you', $page->filter('.wait-hero .wait-kicker')->text());
    }

    // The page has only its h1 above the items, so a lower level would skip one in the outline.
    public function testEachItemHeadingIsAnH2UnderThePageTitle(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertCount(1, $page->filter('main h1'));
        self::assertCount(1, $page->filter('.wait-item > h2'));
        self::assertCount(0, $page->filter('.wait-item h3'));
    }

    // The link opens in the same tab, so it leaves no opener to guard.
    public function testTheStatusPageLinkOpensInTheSameTabWithoutRel(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertNull($page->filter('.wait-item a[href]')->attr('rel'));
        self::assertNull($page->filter('.wait-item a[href]')->attr('target'));
    }

    public function testAHandedOverTaskIsAWaitingItemOfItsProjectWithItsCause(): void
    {
        $this->noticesAre();
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');

        $item = $this->browser->request('GET', '/waiting')->filter('.wait-item');

        self::assertCount(1, $item);
        self::assertSame('Issue 7 of alpha was handed over to you (review_cycles)', $item->filter('h2.wait-lead')->text());
        self::assertSame('Developer', $item->filter('.meta span')->first()->text());
        self::assertStringContainsString('alpha', $item->filter('.meta')->text());
        self::assertStringNotContainsString('All projects', $item->filter('.meta')->text());
        self::assertSame('See the task on the board', $item->filter('a.wait-act.primary b')->text());
    }

    public function testAHandedOverTaskBuiltAgainLeavesThePage(): void
    {
        $this->noticesAre();
        $this->ledger->handOverTask('alpha', 7, 'review_cycles');
        $this->ledger->passBuildStep('alpha', '7', 'build_job');

        self::assertCount(0, $this->browser->request('GET', '/waiting')->filter('.wait-item'));
    }

    public function testAStalledBlockerIsAWaitingItemThatNamesItsFindingAndLinksToItsPullRequest(): void
    {
        $this->noticesAre();
        $this->ledger->stallBlocker('2026-10-28T11:30:00+00:00');

        $page = $this->browser->request('GET', '/waiting');

        $item = $page->filter('.wait-item');
        self::assertCount(1, $item);
        self::assertSame('Blocker #4871 of alpha is held by an open finding: P2: The guard <b>lets</b> all in', $item->filter('h2.wait-lead')->text());
        self::assertSame('Maintainer', $item->filter('.meta span')->first()->text());
        self::assertStringContainsString('Its CI turned green at 2026-10-28 11:00 UTC, the finding is still open', $item->filter('.conseq')->text());
        self::assertSame(['Open the pull request', 'https://github.com/acme/widget/pull/4871'], [$item->filter('a.wait-act.primary b')->text(), $item->filter('a.wait-act.primary')->attr('href')]);
        self::assertSame('1', $page->filter('.rail a.nav[data-k="waiting"] .count')->text());
    }

    #[DataProvider('holdsWithoutAFinding')]
    public function testAStalledBlockerHeldByNoFindingNamesItsHoldAndLinksToItsPullRequest(HeldBy $hold, string $lead, string $state): void
    {
        $this->noticesAre();
        $this->ledger->stallBlockerHeldBy($hold);

        $item = $this->browser->request('GET', '/waiting')->filter('.wait-item');

        self::assertSame($lead, $item->filter('h2.wait-lead')->text());
        self::assertStringContainsString($state, $item->filter('.conseq')->text());
        self::assertStringNotContainsString('finding', $item->text());
        self::assertSame(['Open the pull request', 'https://github.com/acme/widget/pull/4871'], [$item->filter('a.wait-act.primary b')->text(), $item->filter('a.wait-act.primary')->attr('href')]);
    }

    /**
     * @return iterable<string, array{HeldBy, string, string}>
     */
    public static function holdsWithoutAFinding(): iterable
    {
        yield 'a missing approval' => [HeldBy::MissingApproval, 'Blocker #4871 of alpha is held by a missing approval', 'Its CI turned green at 2026-10-28 11:00 UTC, its current version has no approval yet'];
        yield 'a red check' => [HeldBy::RedCheck, 'Blocker #4871 of alpha is held by a red check', 'Its CI turned green at 2026-10-28 11:00 UTC, a check has failed or was cancelled since'];
    }

    public function testAStalledBlockerLeavesThePageWhenItsStallEnds(): void
    {
        $this->noticesAre();
        $this->ledger->stallBlocker('2026-10-28T11:30:00+00:00');
        $this->ledger->endBlockerStall();

        self::assertCount(0, $this->browser->request('GET', '/waiting')->filter('.wait-item'));
    }

    public function testAFiledAdvisoryBlockerIsAWaitingItemThatNamesItsProjectAndIssueAndLinksToTheIssue(): void
    {
        $this->noticesAre();
        $this->alphaIsWatched();
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:30:00+00:00'));

        $page = $this->browser->request('GET', '/waiting');

        $item = $page->filter('.wait-item');
        self::assertCount(1, $item);
        self::assertSame('Advisory blocker #5 of alpha waits for a repair', $item->filter('h2.wait-lead')->text());
        self::assertSame(['Security engineer', 'alpha'], [$item->filter('.meta span')->first()->text(), $item->filter('.meta span')->eq(1)->text()]);
        self::assertStringContainsString('No build starts by itself', $item->filter('.conseq')->text());
        self::assertSame(['Open the issue', 'https://github.com/acme/widget/issues/5'], [$item->filter('a.wait-act.primary b')->text(), $item->filter('a.wait-act.primary')->attr('href')]);
        self::assertSame('1', $page->filter('.rail a.nav[data-k="waiting"] .count')->text());
    }

    public function testAnAdvisoryBlockerFiledTwiceIsOneWaitingItem(): void
    {
        $this->noticesAre();
        $this->alphaIsWatched();
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:30:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:40:00+00:00'));

        self::assertCount(1, $this->browser->request('GET', '/waiting')->filter('.wait-item'));
    }

    public function testAnAdvisoryBlockerLeavesThePageWhenItsAlertEnds(): void
    {
        $this->noticesAre();
        $this->alphaIsWatched();
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:30:00+00:00'));
        $this->ledger->fileAdvisoryBlocker('alpha', 6, new DateTimeImmutable('2026-10-28T11:35:00+00:00'));
        $this->ledger->closeAdvisoryBlocker('alpha', 5);

        self::assertSame(['Advisory blocker #6 of alpha waits for a repair'], $this->browser->request('GET', '/waiting')->filter('h2.wait-lead')->each(static fn (Crawler $lead): string => $lead->text()));
    }

    public function testAnAdvisoryBlockerOlderThanAStalledOneComesFirst(): void
    {
        $this->noticesAre();
        $this->alphaIsWatched();
        $this->ledger->stallBlocker('2026-10-28T11:30:00+00:00');
        $this->ledger->fileAdvisoryBlocker('alpha', 5, new DateTimeImmutable('2026-10-28T11:20:00+00:00'));

        $leads = $this->browser->request('GET', '/waiting')->filter('h2.wait-lead');

        self::assertCount(2, $leads);
        self::assertSame('Advisory blocker #5 of alpha waits for a repair', $leads->first()->text());
    }

    public function testTheOldestNoticeComesFirst(): void
    {
        $this->noticesAre(
            $this->notice('first', new DateTimeImmutable('2026-11-01T08:00:00+00:00'), new DateTimeImmutable('2026-11-01T11:00:00+00:00')),
            $this->notice('second', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')),
        );

        $page = $this->browser->request('GET', '/waiting');

        self::assertStringContainsString('claude_code.first', $page->filter('.wait-item h2')->first()->text());
        self::assertStringContainsString('claude_code.second', $page->filter('.wait-item h2')->last()->text());
    }

    public function testTheWaitingPageSaysNothingNeedsYouWhenNoNoticeWaits(): void
    {
        $this->noticesAre();

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame('Nothing needs you', $page->filter('.empty h2')->text());
        self::assertCount(0, $page->filter('.wait-item'));
    }

    public function testAnUnknownProjectInTheQueryLeavesTheFilterOnEveryProject(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-11-02T08:00:00+00:00'), new DateTimeImmutable('2026-11-02T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting?project=missing');

        self::assertCount(0, $page->filter('[data-project-trail]'));
        self::assertCount(1, $page->filter('.wait-item'));
        self::assertCount(0, $page->filter('.wait-item[data-project]'));
    }

    public function testTheRailEntryOfWaitingOnYouIsCurrentOnThePage(): void
    {
        $this->noticesAre();

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame('/waiting', $page->filter('.rail a.nav[data-k="waiting"]')->attr('href'));
        self::assertSame('page', $page->filter('.rail a.nav[data-k="waiting"]')->attr('aria-current'));
    }

    public function testAKnownProjectFilterLeavesWaitingOnYouTheOnlyCurrentRailEntry(): void
    {
        $this->noticesAre();
        $this->ledger->startRound('round-1', 'acme');

        $page = $this->browser->request('GET', '/waiting?project=acme');

        self::assertCount(1, $page->filter('[data-project-trail]'));
        self::assertSame(['waiting'], $page->filter('.rail a.nav[aria-current]')->each(static fn (Crawler $entry): ?string => $entry->attr('data-k')));
    }

    #[DataProvider('statusPages')]
    public function testTheOutageCardLinksToTheStatusPageOfItsProvider(Provider $provider, string $expected): void
    {
        $this->noticesAre(new OutageNotice(new Account($provider, 'main'), new DateTimeImmutable('2026-11-01T08:00:00+00:00'), new DateTimeImmutable('2026-11-01T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame([$expected], $page->filter('.wait-item a[href]')->each(static fn (Crawler $link): ?string => $link->attr('href')));
    }

    /**
     * @return iterable<string, array{Provider, string}>
     */
    public static function statusPages(): iterable
    {
        yield 'Anthropic' => [Provider::Anthropic, 'https://status.anthropic.com'];
        yield 'Claude Code' => [Provider::ClaudeCode, 'https://status.anthropic.com'];
        yield 'OpenAI' => [Provider::OpenAi, 'https://status.openai.com'];
        yield 'Codex' => [Provider::Codex, 'https://status.openai.com'];
        yield 'an OpenAI-compatible server, which has no status page, so the board' => [Provider::OpenAiCompatible, '/?board=1'];
    }

    public function testMeanwhileListsTheReviewsRunningNowLongestRunningFirstWithHowLongEachRan(): void
    {
        $this->noticesAre();
        $this->ledger->startRoundAt('round-new', new DateTimeImmutable('2026-10-28T11:49:00+00:00'));
        $this->ledger->startRoundAt('round-old', new DateTimeImmutable('2026-10-28T11:18:00+00:00'));

        $page = $this->browser->request('GET', '/waiting');

        $lines = $page->filter('aside.side section[aria-labelledby="meanwhile-h"] li');
        self::assertSame(['/reviews/round-old', '/reviews/round-new'], $lines->filter('a')->each(static fn (Crawler $link): ?string => $link->attr('href')));
        self::assertSame(['alpha', 'alpha'], $lines->each(static fn (Crawler $line): ?string => $line->attr('data-project')));
        self::assertSame(['42 min', '11 min'], $lines->filter('.when')->each(static fn (Crawler $when): string => $when->text()));
    }

    // A round from before the ledger named its change has neither a change nor a number, so the line falls back as the board's card does.
    public function testARunningRoundWithoutAChangeIsNamedAChangeOfItsProject(): void
    {
        $this->noticesAre();
        $this->ledger->startRound('round-1', 'acme');

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame('A change of acme is in review, round 1', $page->filter('#waiting-side li a')->text());
    }

    public function testAJudgedReviewIsNotListedUnderMeanwhile(): void
    {
        $this->noticesAre();
        $this->ledger->startRoundOf('feat/a', 'round-1', 1);
        $this->ledger->judgeRound('round-1');

        $page = $this->browser->request('GET', '/waiting');

        self::assertCount(0, $page->filter('#waiting-side li a'));
        self::assertSame('No review is running now.', $page->filter('#waiting-side section[aria-labelledby="meanwhile-h"] .none')->text());
    }

    public function testYouHandledTodayListsTheOutagesEndedTodayNewestFirstWithTheirUtcTime(): void
    {
        $this->noticesEndedAre(
            new EndedOutageNotice(new Account(Provider::ClaudeCode, 'late'), new DateTimeImmutable('2026-10-28T09:14:00+00:00')),
            new EndedOutageNotice(new Account(Provider::ClaudeCode, 'early'), new DateTimeImmutable('2026-10-28T08:30:00+00:00')),
        );

        $lines = $this->browser->request('GET', '/waiting')->filter('#waiting-side section[aria-labelledby="handled-h"] li');

        self::assertSame(['Readings of account claude_code.late came back', 'Readings of account claude_code.early came back'], $lines->filter('span:first-child')->each(static fn (Crawler $text): string => $text->text()));
        self::assertSame(['09:14 UTC', '08:30 UTC'], $lines->filter('time')->each(static fn (Crawler $time): string => $time->text()));
        self::assertSame('2026-10-28T09:14:00Z', $lines->filter('time')->attr('datetime'));
    }

    public function testYouHandledTodaySaysSoWhenNothingLeftTheListToday(): void
    {
        $this->noticesAre();

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame('Nothing has left the list today.', $page->filter('#waiting-side section[aria-labelledby="handled-h"] .none')->text());
    }

    // The list comes first in the page's order, so a phone shows it first and the keyboard reaches the items before the panels.
    public function testThePanelsFollowTheListInOneSplit(): void
    {
        $this->noticesAre($this->notice('main', new DateTimeImmutable('2026-10-28T08:00:00+00:00'), new DateTimeImmutable('2026-10-28T11:00:00+00:00')));

        $page = $this->browser->request('GET', '/waiting');

        self::assertSame(['waiting-list', 'waiting-side'], $page->filter('.split > *')->each(static fn (Crawler $child): ?string => $child->attr('id')));
        self::assertSame(['Meanwhile', 'You handled today'], $page->filter('#waiting-side h2')->each(static fn (Crawler $heading): string => $heading->text()));
    }

    // The two single-list reads disagree, as if a recovery committed between them, so a page built from both would list the outage twice.
    public function testANoticeThatEndsBetweenReadsIsListedInOnlyOnePanel(): void
    {
        $account = new Account(Provider::ClaudeCode, 'main');
        $ended = new EndedOutageNotice($account, new DateTimeImmutable('2026-10-28T11:30:00+00:00'));
        $stub = self::createStub(OwnerNotices::class);
        $stub->method('stillRunningOldestFirst')->willReturn([$this->notice('main', new DateTimeImmutable('2026-10-28T08:00:00+00:00'), new DateTimeImmutable('2026-10-28T11:00:00+00:00'))]);
        $stub->method('endedOnTheDayOf')->willReturn([$ended]);
        $stub->method('waitingAndEndedOnTheDayOf')->willReturn(new OwnerNoticesOfTheDay([], [$ended]));
        self::getContainer()->set(OwnerNotices::class, $stub);

        $page = $this->browser->request('GET', '/waiting');

        self::assertCount(0, $page->filter('.wait-item'));
        self::assertSame(['Readings of account claude_code.main came back'], $page->filter('#waiting-side section[aria-labelledby="handled-h"] li span:first-child')->each(static fn (Crawler $text): string => $text->text()));
    }

    // Because the alert of a project without a watched repository is left out, as no look at its main would ever end it.
    private function alphaIsWatched(): void
    {
        self::getContainer()->set(WatchedRepositories::class, new WatchedRepositories(['alpha' => ['github' => 'acme/widget']]));
    }

    private function noticesEndedAre(EndedOutageNotice ...$ended): void
    {
        $this->ownerNoticesAre(new OwnerNoticesOfTheDay([], array_values($ended)));
    }

    private function ownerNoticesAre(OwnerNoticesOfTheDay $ofTheDay): void
    {
        $stub = self::createStub(OwnerNotices::class);
        $stub->method('waitingAndEndedOnTheDayOf')->willReturn($ofTheDay);
        self::getContainer()->set(OwnerNotices::class, $stub);
    }

    private function notice(string $account, DateTimeImmutable $lastReading, DateTimeImmutable $noticed): OutageNotice
    {
        return new OutageNotice(new Account(Provider::ClaudeCode, $account), $lastReading, $noticed);
    }

    private function noticesAre(OutageNotice|DrainNotice ...$notices): void
    {
        $this->ownerNoticesAre(new OwnerNoticesOfTheDay(array_values($notices), []));
    }
}
