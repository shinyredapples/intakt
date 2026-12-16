<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckSummary;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepPlace;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepReading;
use Intakt\Plugin\GitHubForge\Infrastructure\GateStepWindow;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SensitiveParameter;

// The log is text the change under test writes to, so each case is a log it could print or a runner end it could not.
#[CoversClass(CheckSummary::class)]
#[CoversClass(LogStamps::class)]
#[CoversClass(GateStepWindow::class)]
#[CoversClass(GateStepReading::class)]
#[CoversClass(GateStepPlace::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(LogMoment::class)]
final class CheckSummaryTest extends TestCase
{
    private const string SUMMARY = '2026-12-11T09:03:10.0010000Z {"result":"fail","failed":["audit"]}';
    private const string CHECK_FAILED = '2026-12-11T09:03:10.5000000Z ##[error]Process completed with exit code 1.';
    // Late enough for every case below, so only the cases about the step's end depend on it.
    private const string LATE_END = '2026-12-11T09:30:00Z';
    private const string CHECK_END = '2026-12-11T09:03:10Z';
    private const string GATE_START = '2026-12-11T09:00:41Z';

    public function testTheSummaryRightBeforeTheGateStepsExitNamesItsFailedGates(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([...$this->gateStep(), 'cs: pass', self::SUMMARY, self::CHECK_FAILED, 'Cleaning up orphan processes']));
    }

    public function testRunnerLinesBetweenTheSummaryAndTheExitKeepTheSummary(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, '2026-12-11T09:03:10.2000000Z ##[debug]Finishing', self::CHECK_FAILED]));
    }

    public function testASummaryPrintedByTheCodeUnderTestNamesNoGateWhenTheStepIsKilledBeforeTheCheckPrintsItsOwn(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), 'cs: pass', self::SUMMARY, '2026-12-11T09:30:00.0000000Z ##[error]Process completed with exit code 137.']));
    }

    public function testASummaryFollowedByAForgedExitNamesNoGateWhenTheStepThenTimesOut(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, "2026-12-11T09:15:41.0000000Z ##[error]The action 'Run the gates' has timed out after 15 minutes."]));
    }

    public function testASummaryFollowedByOtherOutputBeforeTheExitNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, 'tests: fail', self::CHECK_FAILED]));
    }

    public function testASummaryPrintedByAnotherStepNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn(['2026-12-11T09:00:00Z ##[group]Run a different command', '2026-12-11T09:00:00Z ##[endgroup]', self::SUMMARY, self::CHECK_FAILED]));
    }

    public function testAStepHeaderPrintedAfterAForgedSummaryLeavesTheChecksOwnSummaryVouched(): void
    {
        self::assertSame(['tests'], $this->failedGatesIn([
            ...$this->gateStep(),
            '2026-12-11T09:01:00Z {"result":"fail","failed":["audit"]}',
            '2026-12-11T09:01:00Z ##[error]Process completed with exit code 1.',
            '2026-12-11T09:01:00Z ##[group]Run x',
            '2026-12-11T09:01:00Z ##[endgroup]',
            '2026-12-11T09:03:10Z {"result":"fail","failed":["tests"]}',
            self::CHECK_FAILED,
        ]));
    }

    public function testAStepHeaderPrintedInTheGateStepsStartSecondLeavesTheChecksLaterSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->gateStep(),
            '2026-12-11T09:00:41.2000000Z ##[group]Run x',
            '2026-12-11T09:00:41.2010000Z ##[endgroup]',
            self::SUMMARY,
            self::CHECK_FAILED,
        ]));
    }

    public function testAKillAfterAnUnclosedStepHeaderInAShortGateStepsSecondNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([
            ...$this->shortGateStep(),
            '2026-12-11T09:03:10.5100000Z ##[group]Run x',
            '2026-12-11T09:03:10.5200000Z ##[error]Process completed with exit code 137.',
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testAKillInsideAStepHeaderPrintedInTheGateStepsStartSecondNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([
            ...$this->gateStep(),
            '2026-12-11T09:00:41.1500000Z {"result":"fail","failed":["audit"]}',
            '2026-12-11T09:00:41.1600000Z ##[error]Process completed with exit code 1.',
            '2026-12-11T09:00:41.2000000Z ##[group]Run x',
            '2026-12-11T09:00:41.3000000Z ##[error]Process completed with exit code 137.',
            '2026-12-11T09:00:41.4000000Z ##[endgroup]',
        ]));
    }

    public function testAForgedSummaryBehindAStepHeaderNamesNoGateWhenTheStepIsThenKilled(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), '2026-12-11T09:01:00Z ##[group]Run x', '2026-12-11T09:01:00Z ##[endgroup]', self::SUMMARY, self::CHECK_FAILED, '2026-12-11T09:30:00Z ##[error]Process completed with exit code 137.']));
    }

    public function testALaterStepThatFailsAfterTheGateStepCompletedLeavesTheChecksSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->gateStep(),
            self::SUMMARY,
            self::CHECK_FAILED,
            '2026-12-11T09:03:12.0000000Z ##[group]Run cid="$(cat "$RUNNER_TEMP/gates.cid" 2> /dev/null)" || exit 0',
            '2026-12-11T09:03:12.0010000Z ##[endgroup]',
            '2026-12-11T09:03:13.0000000Z {"result":"fail","failed":["tests"]}',
            '2026-12-11T09:03:13.5000000Z ##[error]Process completed with exit code 1.',
        ], self::CHECK_END));
    }

    public function testACleanupStepSucceedingInTheSecondTheGateStepCompletedLeavesTheChecksSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, ...$this->cleanupStepAt('09:03:10', ['{"result":"fail","failed":["tests"]}'])], self::CHECK_END));
    }

    public function testARunnerLineBetweenTheExitAndTheNextStepsHeaderInTheCompletionSecondLeavesTheChecksSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, '2026-12-11T09:03:10.5500000Z ##[debug]Finishing', ...$this->cleanupStepAt('09:03:10', ['Stopped'])], self::CHECK_END));
    }

    public function testTheNextStepsHeaderInTheCompletionSecondEndsAGateStepWhoseExitWasStampedTheSecondBefore(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->gateStep(),
            '2026-12-11T09:03:09.9000000Z {"result":"fail","failed":["audit"]}',
            '2026-12-11T09:03:09.9990000Z ##[error]Process completed with exit code 1.',
            ...$this->cleanupStepAt('09:03:10', ['{"result":"fail","failed":["tests"]}']),
        ], self::CHECK_END));
    }

    public function testAGateStepThatRanWithinItsCompletionSecondIsNotEndedByItsOwnHeader(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            '2026-12-11T09:03:10.0000000Z ##[group]Run set -eu',
            '2026-12-11T09:03:10.0001000Z   "$CI_IMAGE" sh /workspace/.github/ci/run-on-copy.sh bin/check "$@"',
            '2026-12-11T09:03:10.0002000Z ##[endgroup]',
            self::SUMMARY,
            self::CHECK_FAILED,
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testAShortGateStepAfterAnEarlierStepMentioningTheCheckNamesItsFailedGates(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:09'),
            ...$this->shortGateStep(),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testAShortGateStepAfterAnEarlierStepMentioningTheCheckInTheSameSecondNamesItsFailedGates(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:10'),
            ...$this->shortGateStep(),
            ...$this->cleanupStepAt('09:03:10', ['Stopped']),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testASummaryAndExitStampedBeforeTheGateStepStartedLeaveAShortGateStepsOwnSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:09'),
            '2026-12-11T09:03:09.5000000Z {"result":"fail","failed":["tests"]}',
            '2026-12-11T09:03:09.6000000Z ##[error]Process completed with exit code 1.',
            ...$this->shortGateStep(),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testAnUnstampedSummaryAndExitAfterAnEarlierStepsLastStampedLineLeaveAShortGateStepsOwnSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:09'),
            '{"result":"fail","failed":["tests"]}',
            '##[error]Process completed with exit code 1.',
            ...$this->shortGateStep(),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testASummaryAndExitBeforeTheLogsFirstStampedLineCountAsBeforeTheGateStepStarted(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            'test -x bin/check',
            '{"result":"fail","failed":["tests"]}',
            '##[error]Process completed with exit code 1.',
            ...$this->shortGateStep(),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testAnEarlierStepsSummaryAndExitInTheSecondOfAShortGateStepLeaveTheGateStepsOwnSummaryVouched(): void
    {
        self::assertSame(['audit'], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:10'),
            '2026-12-11T09:03:10.0000300Z {"result":"fail","failed":["tests"]}',
            '2026-12-11T09:03:10.0000400Z ##[error]Process completed with exit code 1.',
            ...$this->shortGateStep(),
            ...$this->cleanupStepAt('09:03:10', ['Stopped']),
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testASummaryAfterAnEarlierStepMentioningTheCheckNamesNoGateWhenNoLaterHeaderOpensTheGateStep(): void
    {
        self::assertSame([], $this->failedGatesIn([
            ...$this->earlierStepOnTheCheckAt('09:03:09'),
            '2026-12-11T09:03:10.0000000Z ##[group]Run a different command',
            '2026-12-11T09:03:10.0001000Z ##[endgroup]',
            self::SUMMARY,
            self::CHECK_FAILED,
        ], self::CHECK_END, self::CHECK_END));
    }

    public function testACleanupStepFailingInTheSecondTheGateStepCompletedNamesNoGateBecauseAKillAfterAForgedHeaderPrintsTheSame(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, '2026-12-11T09:03:10.5500000Z ##[debug]Finishing', ...$this->cleanupStepAt('09:03:10', ['##[error]Process completed with exit code 2.'])], self::CHECK_END));
    }

    public function testACleanupStepPrintingAnotherSummaryInTheSecondTheGateStepCompletedNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([
            ...$this->gateStep(),
            self::SUMMARY,
            self::CHECK_FAILED,
            ...$this->cleanupStepAt('09:03:10', ['{"result":"fail","failed":["tests"]}', '##[error]Process completed with exit code 1.']),
        ], self::CHECK_END));
    }

    public function testAForgedExitAndStepHeaderInTheCompletionSecondNameNoGateWhenTheStepIsThenKilled(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, ...$this->cleanupStepAt('09:03:10', ['##[error]Process completed with exit code 137.'])], self::CHECK_END));
    }

    public function testAKilledGateStepFollowedByACleanupStepPrintingASummaryAndExitInTheCompletionSecondNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([
            ...$this->gateStep(),
            self::SUMMARY,
            '2026-12-11T09:03:10.5000000Z ##[error]Process completed with exit code 137.',
            ...$this->cleanupStepAt('09:03:10', ['{"result":"fail","failed":["tests"]}', '##[error]Process completed with exit code 1.']),
        ], self::CHECK_END));
    }

    public function testAnErrorRightAfterTheExitWithoutTheNextStepsHeaderIsCountedAsTheGateSteps(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, '2026-12-11T09:03:10.9000000Z ##[error]Process completed with exit code 2.'], self::CHECK_END));
    }

    public function testAForgedExitFollowedByATimeoutInTheCompletionSecondNamesNoGate(): void
    {
        self::assertSame([], $this->failedGatesIn([...$this->gateStep(), self::SUMMARY, self::CHECK_FAILED, "2026-12-11T09:03:10.9000000Z ##[error]The action 'Run the gates' has timed out after 15 minutes."], self::CHECK_END));
    }

    public function testASummaryWithABytePastValidUtf8FailsTheReadAsNotJson(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary that is not JSON.'));

        $this->failedGatesIn([...$this->gateStep(), "2026-12-11T09:03:10.0010000Z {\"result\":\"fail\",\"failed\":[\"au\xC3(dit\"]}", self::CHECK_FAILED]);
    }

    public function testAGateNameOfSixtyFourCharactersIsNamed(): void
    {
        $gate = 'a'.str_repeat('b', 63);

        self::assertSame([$gate], $this->failedGatesIn([...$this->gateStep(), sprintf('{"result":"fail","failed":["%s"]}', $gate), self::CHECK_FAILED]));
    }

    public function testAGateNameOfSixtyFiveCharactersFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary without a list of gate names.'));

        $this->failedGatesIn([...$this->gateStep(), sprintf('{"result":"fail","failed":["%s"]}', 'a'.str_repeat('b', 64)), self::CHECK_FAILED]);
    }

    public function testAPassThatListsAGateFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.'));

        $this->failedGatesIn([...$this->gateStep(), '{"result":"pass","failed":["audit"]}', self::CHECK_FAILED]);
    }

    public function testAResultThatIsNeitherPassNorFailFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary whose result does not match its failed gates.'));

        $this->failedGatesIn([...$this->gateStep(), '{"result":"skipped","failed":["audit"]}', self::CHECK_FAILED]);
    }

    public function testAFailedListThatIsAJsonObjectFailsTheRead(): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a gate summary without a list of gate names.'));

        $this->failedGatesIn([...$this->gateStep(), '{"result":"fail","failed":{"0":"audit"}}', self::CHECK_FAILED]);
    }

    public function testAMalformedSummaryLeavesNoLogTextInTheTraceOfItsFailure(): void
    {
        $ignored = ini_set('zend.exception_ignore_args', '0');
        try {
            $this->failedGatesIn([...$this->gateStep(), '{"result":"fail","failed":["private-log-marker"', self::CHECK_FAILED]);
            self::fail('A summary that is not JSON fails the read.');
        } catch (ForgeReadFailed $failure) {
            self::assertNull($failure->getPrevious());
            // print_r, because the frames' arguments hold objects that refer back to themselves, which var_export refuses with a warning.
            self::assertStringNotContainsString('private-log-marker', print_r($failure->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }
    }

    /**
     * @return list<string>
     */
    private function gateStep(): array
    {
        return [
            "\u{FEFF}2026-12-11T09:00:41.1000000Z ##[group]Run set -eu",
            '2026-12-11T09:00:41.1010000Z set -eu',
            '2026-12-11T09:00:41.1020000Z   "$CI_IMAGE" sh /workspace/.github/ci/run-on-copy.sh bin/check "$@"',
            '2026-12-11T09:00:41.1030000Z ##[endgroup]',
        ];
    }

    /**
     * @return list<string>
     */
    private function earlierStepOnTheCheckAt(string $second): array
    {
        return [
            sprintf('2026-12-11T%s.0000000Z ##[group]Run test -x bin/check', $second),
            sprintf('2026-12-11T%s.0000100Z test -x bin/check', $second),
            sprintf('2026-12-11T%s.0000200Z ##[endgroup]', $second),
        ];
    }

    /**
     * @return list<string>
     */
    private function shortGateStep(): array
    {
        return [
            '2026-12-11T09:03:10.0001000Z ##[group]Run set -eu',
            '2026-12-11T09:03:10.0002000Z   "$CI_IMAGE" sh /workspace/.github/ci/run-on-copy.sh bin/check "$@"',
            '2026-12-11T09:03:10.0003000Z ##[endgroup]',
            self::SUMMARY,
            self::CHECK_FAILED,
        ];
    }

    /**
     * @param list<string> $output
     *
     * @return list<string>
     */
    private function cleanupStepAt(string $second, array $output): array
    {
        $lines = [
            sprintf('2026-12-11T%s.6000000Z ##[group]Run cid="$(cat "$RUNNER_TEMP/gates.cid" 2> /dev/null)" || exit 0', $second),
            sprintf('2026-12-11T%s.6010000Z ##[endgroup]', $second),
        ];
        foreach ($output as $index => $text) {
            $lines[] = sprintf('2026-12-11T%s.%d000000Z %s', $second, 7 + $index, $text);
        }

        return $lines;
    }

    /**
     * @param list<string> $log
     *
     * @return list<string>
     */
    private function failedGatesIn(#[SensitiveParameter] array $log, string $gateStepEnd = self::LATE_END, string $gateStepStart = self::GATE_START): array
    {
        $stamps = new LogStamps(new GitHubMoments());

        return new CheckSummary($stamps)->failedGatesIn($log, new GateStepWindow($stamps->momentOf($gateStepStart), $stamps->momentOf($gateStepEnd)));
    }
}
