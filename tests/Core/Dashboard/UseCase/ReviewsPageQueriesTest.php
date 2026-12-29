<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviews;
use Intakt\Core\Dashboard\UseCase\ListReviews\ListReviewsController;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\UseCase\RunReviewRound\RoundLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Component\HttpKernel\Profiler\Profiler;

// Measured with the profiler on the real Doctrine ledger, because a page that reads the ledger once per round shows up only in the number of its queries.
#[Group('persistence')]
#[CoversClass(ListReviewsController::class)]
#[UsesClass(LedgerReviews::class)]
final class ReviewsPageQueriesTest extends WebTestCase
{
    private KernelBrowser $browser;

    private RoundFixture $fixture;

    // Fifteen, as for one round, because the catch-up reviews take one read of their five kinds of row, the merges at the review budget take one read of the verdict steps while the budget merged none (#4612), the endings of the unjudged rounds come from one lookup per page read, which reads the rounds a replaced head ended once for them all (#5958), the shell takes the controller's project names instead of reading them again, it reads the outage notices, the drains in effect, the handed-over tasks, the stalled blockers and the advisory alerts once each for the You count, the filter's built projects come from the kept build state (its applied position, the newest build step and its rows) instead of a read of the whole ledger (#5085), and the filter's reviewed projects come from one read of the review starts, which decides no round and so needs no endings lookup (#5267), whatever the rounds.
    public function testTheReviewsPageWithThreeRoundsRunsFifteenQueries(): void
    {
        $this->givenRounds(3);

        self::assertSame(15, $this->queriesOfTheReviewsPage());
    }

    public function testSeveralCatchUpsWithTheirRunsTakeNoMoreQueriesThanOne(): void
    {
        $this->givenRounds(1);
        $this->givenACatchUp(1);
        $withOne = $this->queriesOfTheReviewsPage();

        $this->givenACatchUp(2, Decision::Approve);
        $this->givenACatchUp(3, Decision::Changes);
        $this->givenACatchUp(4, Decision::Blocked);

        self::assertSame([15, 15], [$withOne, $this->queriesOfTheReviewsPage()]);
        self::assertCount(4, $this->browser->getCrawler()->filter('#catch-ups tbody tr'));
    }

    protected function setUp(): void
    {
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:7780']);
        $this->browser->disableReboot();
        self::clockAt('2026-10-30 12:00:00 UTC');
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function givenRounds(int $count): void
    {
        foreach (range(1, $count) as $change) {
            $this->fixture->startFor('feat/change-'.$change, $this->fixture->bus, 1);
        }
    }

    private function givenACatchUp(int $change, ?Decision $decision = null): void
    {
        $ledger = self::getContainer()->get(RoundLedger::class);
        $due = new CatchUpDue('round-'.$change, 'role-1-id', 'role-1', Tier::Standard, 'alpha', 'https://github.com/acme/widgets/pull/'.$change, str_repeat('1', 40), str_repeat('2', 40), str_repeat('3', 40), new DateTimeImmutable('2026-10-28T09:00:00+00:00'), false);
        $ledger->catchUpDue($due);

        if ($decision instanceof Decision) {
            $ledger->catchUpEnded(new CatchUpEnded($due->round, $due->reviewer, 'run-1', $decision));
        }
    }

    private function queriesOfTheReviewsPage(): int
    {
        // The kernel is not rebooted before the request, so without this the profile would also count the queries that wrote the rounds.
        $profiler = self::getContainer()->get('profiler');
        self::assertInstanceOf(Profiler::class, $profiler);
        $profiler->reset();
        $this->browser->enableProfiler();
        $this->browser->request('GET', '/reviews');
        self::assertResponseIsSuccessful();
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $queries = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $queries);

        return $queries->getQueryCount();
    }
}
