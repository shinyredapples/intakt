<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowStatus;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BoardColumn;
use Intakt\Core\Dashboard\Domain\GreenHeadWait;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Dashboard\UseCase\ShowStatus\OverdueGreenHeads;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Core\Review\Contract\ReviewRetries;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEnds;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\GreenHead;
use Intakt\Core\Watcher\Contract\GreenHeads;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OverdueGreenHeads::class)]
#[CoversClass(GreenHeadWait::class)]
#[UsesClass(GreenHead::class)]
#[UsesClass(Board::class)]
#[UsesClass(BoardColumn::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(RoundPlace::class)]
#[UsesClass(RoundEnding::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(PublishedReviews::class)]
#[UsesClass(HandedOverChanges::class)]
#[UsesClass(ConfiguredProjectModes::class)]
final class OverdueGreenHeadsTest extends TestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ROUND = '11111111-1111-4111-8111-111111111111';

    /** @var list<GreenHead> */
    private array $green = [];

    /** @var list<string> */
    private array $published = [];

    /** @var list<string> */
    private array $asked = [];

    private ProjectMode $mode = ProjectMode::ReviewerForLoop;

    public function testALiveProjectListsOnlyTheHeadHandedToIntaktBecauseNoOtherVerdictIsEverPublished(): void
    {
        $this->mode = ProjectMode::Live;
        $this->green = [
            $this->head('1', new DateTimeImmutable('2026-11-02T10:00:00+00:00')),
            $this->head('2', new DateTimeImmutable('2026-11-02T10:00:00+00:00')),
        ];

        self::assertSame(['2'], $this->changesOf($this->overdue('2')));
    }

    public function testAHeadGreenForTwentyMinutesIsListedAndOneSecondFewerIsNot(): void
    {
        $this->green = [
            $this->head('1', new DateTimeImmutable('2026-11-02T11:40:00+00:00')),
            $this->head('2', new DateTimeImmutable('2026-11-02T11:40:01+00:00')),
        ];

        self::assertSame(['1'], $this->changesOf($this->overdue()));
        self::assertSame(['2026-11-02T11:40:00+00:00'], $this->sinceOf($this->overdue()));
    }

    public function testTheCutoffTheWatcherIsAskedForIsTwentyMinutesBeforeNow(): void
    {
        $asked = null;
        $green = self::createMock(GreenHeads::class);
        $green->expects(self::once())->method('since')->willReturnCallback(static function (DateTimeImmutable $moment) use (&$asked): array {
            $asked = $moment;

            return [];
        });

        new OverdueGreenHeads($green, $this->publishedReviews(), self::createStub(ReviewRetries::class))->in(new DateTimeImmutable('2026-11-02T12:00:00+00:00'), $this->board());

        self::assertEquals(new DateTimeImmutable('2026-11-02T11:40:00+00:00'), $asked);
    }

    /**
     * @return iterable<string, array{?ReviewedRound, GreenHeadWait}>
     */
    public static function waits(): iterable
    {
        $start = static fn (): ReviewedRound => new ReviewedRound(new RoundStart(self::ROUND, 'alpha', 2), new RoundPlace('1', 1), new DateTimeImmutable('2026-11-02T12:00:00+00:00'), null);

        yield 'no round on the board yet' => [null, GreenHeadWait::Queued];
        yield 'reviewers working' => [$start(), GreenHeadWait::InReview];
        yield 'judged and never published' => [$start()->checkedWith([], new DateTimeImmutable('2026-11-02T12:00:00+00:00')), GreenHeadWait::NotPublished];
        yield 'ended without the judge' => [$start()->endedAs(new RoundEnding(RoundEnds::NoOutcomeInTime, 'Too slow.')), GreenHeadWait::EndedWithoutVerdict];
    }

    #[DataProvider('waits')]
    public function testEachStageOfAnUnpublishedReviewGivesItsWaitReason(?ReviewedRound $round, GreenHeadWait $reason): void
    {
        $this->green = [new GreenHead('alpha', '1', self::HEAD, new DateTimeImmutable('2026-11-02T10:00:00+00:00'), self::ROUND)];

        $listed = new OverdueGreenHeads($this->greenHeads(), $this->publishedReviews(), $this->retries())->in(new DateTimeImmutable('2026-11-02T12:00:00+00:00'), $this->board($round));

        self::assertSame($reason->value, $listed['alpha'][0]['reason']);
    }

    public function testAHeadWithoutARoundWaitsToStart(): void
    {
        $this->green = [new GreenHead('alpha', '1', self::HEAD, new DateTimeImmutable('2026-11-02T10:00:00+00:00'), null)];

        self::assertSame('waiting_to_start', $this->overdue()['alpha'][0]['reason']);
    }

    public function testAHeadWhoseExactCommitHasAPublishedVerdictIsNotListed(): void
    {
        $this->green = [$this->head('1', new DateTimeImmutable('2026-11-02T10:00:00+00:00'))];
        $this->published = ['alpha|1|'.self::HEAD];

        self::assertSame([], $this->overdue());
        self::assertSame(['alpha|1|'.self::HEAD], $this->asked);
    }

    public function testAVerdictOfAnotherCommitOrAnotherProjectLeavesTheHeadListed(): void
    {
        $this->green = [$this->head('1', new DateTimeImmutable('2026-11-02T10:00:00+00:00'))];
        $this->published = ['alpha|1|'.str_repeat('b', 40), 'beta|1|'.self::HEAD];

        self::assertSame(['1'], $this->changesOf($this->overdue()));
    }

    private function head(string $change, DateTimeImmutable $since): GreenHead
    {
        return new GreenHead('alpha', $change, self::HEAD, $since, null);
    }

    /**
     * @return array<string, list<array{change: string, head: string, green_since: string, reason: string}>>
     */
    private function overdue(?string $handedToIntakt = null): array
    {
        return new OverdueGreenHeads($this->greenHeads(), $this->publishedReviews($handedToIntakt), $this->retries())->in(new DateTimeImmutable('2026-11-02T12:00:00+00:00'), $this->board());
    }

    private function publishedReviews(?string $handedToIntakt = null): PublishedReviews
    {
        $ledger = new InMemoryLedger();

        if (null !== $handedToIntakt) {
            $ledger->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => 'alpha', 'change' => $handedToIntakt], JSON_THROW_ON_ERROR)));
        }

        return new PublishedReviews(new ConfiguredProjectModes(['alpha' => $this->mode->value]), new HandedOverChanges($ledger));
    }

    private function greenHeads(): GreenHeads
    {
        $green = self::createStub(GreenHeads::class);
        $green->method('since')->willReturnCallback(fn (DateTimeImmutable $moment): array => array_values(array_filter($this->green, static fn (GreenHead $head): bool => $head->greenSince <= $moment)));

        return $green;
    }

    private function retries(): ReviewRetries
    {
        $retries = self::createStub(ReviewRetries::class);
        $retries->method('verdictAt')->willReturnCallback(function (string $project, string $change, CommitId $head): HeadVerdict {
            $key = $project.'|'.$change.'|'.$head->hash;
            $this->asked[] = $key;

            return in_array($key, $this->published, true) ? HeadVerdict::published(null) : HeadVerdict::unpublished();
        });

        return $retries;
    }

    private function board(?ReviewedRound $round = null): Board
    {
        return new Board(new DateTimeImmutable('2026-11-02T12:00:00+00:00'), $round instanceof ReviewedRound ? [new Review([$round])] : []);
    }

    /**
     * @param array<string, list<array{change: string, head: string, green_since: string, reason: string}>> $overdue
     *
     * @return list<string>
     */
    private function changesOf(array $overdue): array
    {
        return array_column($overdue['alpha'] ?? [], 'change');
    }

    /**
     * @param array<string, list<array{change: string, head: string, green_since: string, reason: string}>> $overdue
     *
     * @return list<string>
     */
    private function sinceOf(array $overdue): array
    {
        return array_column($overdue['alpha'] ?? [], 'green_since');
    }
}
