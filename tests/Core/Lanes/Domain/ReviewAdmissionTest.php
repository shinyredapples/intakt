<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiRuns;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ReviewAdmission::class)]
#[CoversClass(LookedHead::class)]
#[UsesClass(HeadLook::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(CiState::class)]
#[UsesClass(GitHubCiRuns::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(RepositoryAddress::class)]
final class ReviewAdmissionTest extends TestCase
{
    // The recorded GitHub answers' head, because the mapping keeps only the runs of the head it was asked about.
    private const string HEAD = '1111111111111111111111111111111111111111';

    private MockClock $clock;

    public function testAHeadWithFinishedCiIsTakenBeforeAHeadWithPendingCi(): void
    {
        $pending = $this->looked('pending', 'runs_in_progress.json', pendingSince: '09:00');
        $finished = $this->looked('finished', 'runs_green.json', ciFinishedAt: '09:59');

        self::assertSame(['finished'], $this->admitted([$pending, $finished], 1));
    }

    public function testAHeadPendingForThirtyMinutesIsAdmittedByAge(): void
    {
        $pending = $this->looked('pending', 'runs_in_progress.json', pendingSince: '09:30');

        self::assertSame(['pending'], $this->admitted([$pending], 1));
    }

    public function testAHeadPendingForTwentyNineMinutesIsNotAdmitted(): void
    {
        $pending = $this->looked('pending', 'runs_in_progress.json', pendingSince: '09:31');

        self::assertSame([], $this->admitted([$pending], 1));
    }

    public function testAPendingHeadWithoutAPendingSinceIsNotAdmitted(): void
    {
        $pending = $this->looked('pending', 'runs_in_progress.json');

        self::assertSame([], $this->admitted([$pending], 1));
    }

    public function testAFinishedHeadTakenFirstDoesNotLeaveASecondFreeSlotIdle(): void
    {
        $pending = $this->looked('pending', 'runs_in_progress.json', pendingSince: '09:00');
        $finished = $this->looked('finished', 'runs_green.json', ciFinishedAt: '09:59');

        self::assertSame(['finished', 'pending'], $this->admitted([$pending, $finished], 2));
    }

    public function testNoMoreHeadsAreTakenThanThereAreFreeSlots(): void
    {
        $heads = [
            $this->looked('first', 'runs_green.json', ciFinishedAt: '09:10'),
            $this->looked('second', 'runs_green.json', ciFinishedAt: '09:20'),
            $this->looked('aged', 'runs_in_progress.json', pendingSince: '09:00'),
        ];

        self::assertSame(['first', 'second'], $this->admitted($heads, 2));
    }

    public function testNoHeadIsTakenWithoutAFreeSlot(): void
    {
        $finished = $this->looked('finished', 'runs_green.json', ciFinishedAt: '09:59');

        self::assertSame([], $this->admitted([$finished], 0));
    }

    public function testFinishedHeadsAreTakenInTheOrderTheirCiFinished(): void
    {
        $later = $this->looked('later', 'runs_green.json', ciFinishedAt: '09:50');
        $earlier = $this->looked('earlier', 'runs_green.json', ciFinishedAt: '09:40');

        self::assertSame(['earlier', 'later'], $this->admitted([$later, $earlier], 2));
    }

    // A look that found CI finished but got no number writes no mark, so the head counts as finished now.
    public function testAFinishedHeadWithoutAMarkGoesAfterMarkedOnes(): void
    {
        $unmarked = $this->looked('unmarked', 'runs_green.json');
        $marked = $this->looked('marked', 'runs_green.json', ciFinishedAt: '09:59');

        self::assertSame(['marked', 'unmarked'], $this->admitted([$unmarked, $marked], 2));
    }

    public function testAgedPendingHeadsAreTakenOldestFirst(): void
    {
        $younger = $this->looked('younger', 'runs_in_progress.json', pendingSince: '09:20');
        $older = $this->looked('older', 'runs_in_progress.json', pendingSince: '09:10');

        self::assertSame(['older'], $this->admitted([$younger, $older], 1));
    }

    // Red CI keeps the pendingSince an earlier pending look wrote, so only the latest look may decide.
    public function testAFailedHeadIsNeverTakenAlsoWhenItWasPendingLongAgo(): void
    {
        $failed = $this->looked('failed', 'runs_failed.json', pendingSince: '09:00');

        self::assertSame([], $this->admitted([$failed], 1));
    }

    public function testAHeadWithoutRunsIsStillNotAdmittedThirtyMinutesLater(): void
    {
        $withoutRuns = $this->looked('without runs', 'runs_none.json');
        $this->clock->sleep(30 * 60);

        self::assertSame([], $this->admitted([$withoutRuns], 1));
    }

    public function testAnUnreadHeadIsNotTaken(): void
    {
        $unread = new LookedHead($this->head('unread', '09:00', null), HeadLook::Unread);

        self::assertSame([], $this->admitted([$unread], 1));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-06 10:00:00 UTC');
    }

    private function looked(string $change, string $runs, ?string $pendingSince = null, ?string $ciFinishedAt = null): LookedHead
    {
        return new LookedHead($this->head($change, $pendingSince, $ciFinishedAt), HeadLook::of($this->recorded($runs)));
    }

    private function head(string $change, ?string $pendingSince, ?string $ciFinishedAt): ReviewLaneHead
    {
        $queuedAt = $this->at('08:00');

        return new ReviewLaneHead(Uuid::v7(), 'alpha', $change, self::HEAD, $queuedAt, $this->atOrNull($pendingSince), $this->atOrNull($ciFinishedAt), 1, null === $ciFinishedAt ? null : 1);
    }

    // Replays what GitHub answered through the real mapping, so the fold sees the runs a live read would give.
    private function recorded(string $runs): CiState
    {
        $head = new CommitId(self::HEAD);
        $answers = ['workflow_runs' => $this->fixture($runs), 'check_suites' => $this->fixture('suites_none.json')];

        return new CiState($head, new GitHubCiRuns(new GitHubMoments(), new MockClock('2026-11-25 10:00:00 UTC'))->ofHead(new RepositoryAddress('acme', 'widgets'), $head, $answers));
    }

    /**
     * @return array<mixed>
     */
    private function fixture(string $name): array
    {
        $content = file_get_contents(dirname(__DIR__, 3).'/Plugin/GitHubForge/Fixtures/'.$name);
        self::assertIsString($content);
        $answer = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return $answer;
    }

    private function atOrNull(?string $time): ?DateTimeImmutable
    {
        return null === $time ? null : $this->at($time);
    }

    private function at(string $time): DateTimeImmutable
    {
        return $this->clock->now()->modify($time);
    }

    /**
     * @param list<LookedHead> $heads
     *
     * @return list<string>
     */
    private function admitted(array $heads, int $freeSlots): array
    {
        $taken = new ReviewAdmission()->take($heads, $this->clock->now(), $freeSlots);

        return array_map(static fn (ReviewLaneHead $head): string => $head->change, $taken);
    }
}
