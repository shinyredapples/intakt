<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Domain;

use DateInterval;
use DateTimeImmutable;
use Intakt\Core\Watcher\Domain\AdmissionDecision;
use Intakt\Core\Watcher\Domain\CiWait;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdmissionDecision::class)]
#[CoversClass(HeadDecision::class)]
#[UsesClass(CiState::class)]
#[UsesClass(CiWait::class)]
#[UsesClass(CiRun::class)]
#[UsesClass(CiRunOrigin::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(ChangeId::class)]
final class AdmissionDecisionTest extends TestCase
{
    public function testAHeadWithARunStillGoingIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admission(CiRunState::Succeeded, CiRunState::Unfinished));
    }

    public function testAHeadWithoutRunsYetIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admission());
    }

    public function testAFinishedHeadIsTakenBeforeAPendingOne(): void
    {
        $pending = new HeadDecision($this->open('1'), HeadAdmission::Pending);
        $finished = new HeadDecision($this->open('2'), HeadAdmission::Green);
        $missed = new HeadDecision($this->open('3'), HeadAdmission::MissedStart);

        $ordered = new AdmissionDecision()->order([$pending, $missed, $finished]);

        self::assertSame([$finished, $pending, $missed], $ordered);
    }

    public function testAHeadAdmittedByAgeIsTakenAfterEveryFinishedHeadAndBeforeAWaitingOne(): void
    {
        $aged = new HeadDecision($this->open('1'), HeadAdmission::AdmittedByAge);
        $pending = new HeadDecision($this->open('2'), HeadAdmission::Pending);
        $finished = new HeadDecision($this->open('3'), HeadAdmission::Green);

        $ordered = new AdmissionDecision()->order([$aged, $pending, $finished]);

        self::assertSame([$finished, $aged, $pending], $ordered);
    }

    public function testAHeadPendingForThirtyMinutesIsAdmittedByAge(): void
    {
        self::assertSame(HeadAdmission::AdmittedByAge, $this->admitted(1800, CiRunState::Unfinished));
        self::assertTrue(new HeadDecision($this->open('1'), HeadAdmission::AdmittedByAge)->startsRound());
    }

    public function testAHeadPendingForJustUnderThirtyMinutesStaysPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admitted(1799, CiRunState::Unfinished));
    }

    public function testAHeadPendingForLongStillGoesRedWhenARunFailed(): void
    {
        self::assertSame(HeadAdmission::Red, $this->admitted(7200, CiRunState::Unfinished, CiRunState::Failed));
    }

    public function testAHeadWithoutRunsForTenMinutesIsAMissedStart(): void
    {
        self::assertSame(HeadAdmission::MissedStart, $this->admitted(600));
    }

    public function testAHeadWithoutRunsForJustUnderTenMinutesIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admitted(599));
    }

    public function testANudgedHeadGetsAFurtherTenMinutesBeforeItIsAMissedStartAgain(): void
    {
        $ci = new CiState(new CommitId(str_repeat('a', 40)), []);

        self::assertSame(HeadAdmission::Pending, new AdmissionDecision()->admissionOf($ci, $this->wait(1200, 599)));
        self::assertSame(HeadAdmission::MissedStart, new AdmissionDecision()->admissionOf($ci, $this->wait(1200, 600)));
    }

    public function testAHeadWhoseRunsAllSucceededIsGreen(): void
    {
        self::assertSame(HeadAdmission::Green, $this->admission(CiRunState::Succeeded, CiRunState::Succeeded));
    }

    public function testAFailedRunMakesTheHeadRedEvenWhileOthersStillGo(): void
    {
        self::assertSame(HeadAdmission::Red, $this->admission(CiRunState::Unfinished, CiRunState::Failed));
    }

    public function testACancelledRunNothingReplacedIsPendingNotRed(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admission(CiRunState::Cancelled));
    }

    public function testACancelledRunIsIgnoredWhenANewerRunOfTheSameOriginReplacedIt(): void
    {
        $runs = [$this->ciRun(CiRunState::Cancelled, 0), $this->ciRun(CiRunState::Succeeded, 5), $this->ciRun(CiRunState::Succeeded, 0, new CiRunOrigin('lint', 'pull_request', new ChangeId('7')))];

        self::assertSame(HeadAdmission::Green, $this->admissionOfRuns(...$runs));
    }

    public function testACancelledRunNewerThanTheSucceededOneIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Cancelled, 5), $this->ciRun(CiRunState::Succeeded, 0)));
    }

    public function testACancelledRunOfAnotherNameIsNotReplaced(): void
    {
        $lint = new CiRunOrigin('lint', 'pull_request', new ChangeId('7'));

        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Cancelled, 0), $this->ciRun(CiRunState::Succeeded, 5, $lint)));
    }

    public function testACancelledRunIsNotReplacedByANewerRunOfAnotherEvent(): void
    {
        $push = new CiRunOrigin('ci', 'push', new ChangeId('7'));

        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Cancelled, 0), $this->ciRun(CiRunState::Succeeded, 5, $push)));
    }

    public function testACancelledRunIsNotReplacedByANewerRunForAnotherPullRequest(): void
    {
        $other = new CiRunOrigin('ci', 'pull_request', new ChangeId('8'));

        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Cancelled, 0), $this->ciRun(CiRunState::Succeeded, 5, $other)));
    }

    public function testARunThatNeverStartedIsIgnoredWhenANewerGreenRunOfTheSameOriginExists(): void
    {
        self::assertSame(HeadAdmission::Green, $this->admissionOfRuns($this->ciRun(CiRunState::Queued, 0), $this->ciRun(CiRunState::Succeeded, 5)));
    }

    public function testARunThatNeverStartedNextToANewerRedRunOfTheSameOriginIsRed(): void
    {
        self::assertSame(HeadAdmission::Red, $this->admissionOfRuns($this->ciRun(CiRunState::Queued, 0), $this->ciRun(CiRunState::Failed, 5)));
    }

    public function testARunThatNeverStartedAndNothingReplacedIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admission(CiRunState::Queued));
    }

    public function testARunThatStartedStaysPendingNextToANewerGreenRunOfTheSameOrigin(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Unfinished, 0), $this->ciRun(CiRunState::Succeeded, 5)));
    }

    public function testARunThatNeverStartedIsNotReplacedByANewerRunOfAnotherName(): void
    {
        $lint = new CiRunOrigin('lint', 'pull_request', new ChangeId('7'));

        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Queued, 0), $this->ciRun(CiRunState::Succeeded, 5, $lint)));
    }

    public function testARunThatNeverStartedNewerThanTheSucceededOneIsPending(): void
    {
        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns($this->ciRun(CiRunState::Queued, 5), $this->ciRun(CiRunState::Succeeded, 0)));
    }

    public function testARunThatNeverStartedIsIgnoredWhenAGreenRunOfTheSameOriginCreatedInTheSameSecondHasAHigherNumber(): void
    {
        $origin = new CiRunOrigin('ci', 'pull_request', new ChangeId('7'));
        $at = new DateTimeImmutable('2026-11-02T10:00:00+00:00');

        self::assertSame(HeadAdmission::Green, $this->admissionOfRuns(new CiRun($origin, CiRunState::Succeeded, $at, 2), new CiRun($origin, CiRunState::Queued, $at, 1)));
    }

    public function testARunThatNeverStartedStaysPendingWhenAGreenRunOfTheSameOriginCreatedInTheSameSecondHasNoNumber(): void
    {
        $origin = new CiRunOrigin('ci', 'pull_request', new ChangeId('7'));
        $at = new DateTimeImmutable('2026-11-02T10:00:00+00:00');

        self::assertSame(HeadAdmission::Pending, $this->admissionOfRuns(new CiRun($origin, CiRunState::Succeeded, $at), new CiRun($origin, CiRunState::Queued, $at)));
    }

    public function testOnlyAGreenHeadStartsARound(): void
    {
        self::assertTrue($this->decided('1', HeadAdmission::Green)->startsRound());
        self::assertFalse($this->decided('1', HeadAdmission::Red)->startsRound());
        self::assertFalse($this->decided('1', HeadAdmission::Pending)->startsRound());
    }

    public function testHeadsWithFinishedCiComeBeforeHeadsWhoseCiRuns(): void
    {
        $ordered = new AdmissionDecision()->order([
            $this->decided('1', HeadAdmission::Pending),
            $this->decided('2', HeadAdmission::Green),
            $this->decided('3', HeadAdmission::Red),
        ]);

        self::assertSame(['2', '3', '1'], $this->ids($ordered));
    }

    public function testRunningHeadsKeepTheirPlaceAmongThemselves(): void
    {
        $ordered = new AdmissionDecision()->order([
            $this->decided('1', HeadAdmission::Pending),
            $this->decided('2', HeadAdmission::Pending),
            $this->decided('3', HeadAdmission::Green),
            $this->decided('4', HeadAdmission::Pending),
        ]);

        self::assertSame(['3', '1', '2', '4'], $this->ids($ordered));
    }

    private function admission(CiRunState ...$states): HeadAdmission
    {
        return $this->admissionOfRuns(...array_map(fn (CiRunState $state): CiRun => $this->ciRun($state, 0), $states));
    }

    private function ciRun(CiRunState $state, int $minutesAfterTen, ?CiRunOrigin $origin = null): CiRun
    {
        $startedAt = new DateTimeImmutable('2026-11-02T10:00:00+00:00')->add(new DateInterval('PT'.$minutesAfterTen.'M'));

        return new CiRun($origin ?? new CiRunOrigin('ci', 'pull_request', new ChangeId('7')), $state, $startedAt);
    }

    private function admitted(int $waitedSeconds, CiRunState ...$states): HeadAdmission
    {
        $runs = array_map(fn (CiRunState $state): CiRun => $this->ciRun($state, 0), $states);

        return new AdmissionDecision()->admissionOf(new CiState(new CommitId(str_repeat('a', 40)), array_values($runs)), $this->wait($waitedSeconds));
    }

    private function open(string $change): OpenChange
    {
        return new OpenChange(new ChangeId($change), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-02T09:00:00+00:00'));
    }

    private function wait(int $waitedSeconds = 0, ?int $nudgedSecondsAgo = null): CiWait
    {
        $now = new DateTimeImmutable('2026-11-02T10:00:00+00:00');

        return new CiWait($now->modify(sprintf('-%d seconds', $waitedSeconds)), null === $nudgedSecondsAgo ? null : $now->modify(sprintf('-%d seconds', $nudgedSecondsAgo)), $now);
    }

    private function admissionOfRuns(CiRun ...$runs): HeadAdmission
    {
        return new AdmissionDecision()->admissionOf(new CiState(new CommitId(str_repeat('a', 40)), array_values($runs)), $this->wait());
    }

    private function decided(string $id, HeadAdmission $admission): HeadDecision
    {
        return new HeadDecision(new OpenChange(new ChangeId($id), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-02T10:00:00+00:00')), $admission);
    }

    /**
     * @param list<HeadDecision> $decisions
     *
     * @return list<string>
     */
    private function ids(array $decisions): array
    {
        return array_map(static fn (HeadDecision $decision): string => $decision->change->id->value, $decisions);
    }
}
