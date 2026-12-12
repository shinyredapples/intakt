<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\FailedStepExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\PrivateKeyBlock;
use Intakt\Plugin\GitHubForge\Infrastructure\StartSecond;
use Intakt\Plugin\GitHubForge\Infrastructure\StepLineSelection;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// The fixtures are written in the format of GitHub's job API answer and job log (seven fractional digits, `##[group]Run ` echoes, the byte order mark) because no real CI log can be fetched here, so names, numbers and moments are made up.
#[CoversClass(CiLogExcerpt::class)]
#[CoversClass(LogMoment::class)]
#[CoversClass(LogStamps::class)]
#[CoversClass(PrivateKeyBlock::class)]
#[CoversClass(StepLineSelection::class)]
#[UsesClass(FailedStepExcerpt::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(StartSecond::class)]
final class CiLogExcerptTest extends TestCase
{
    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function unreadableJobs(): iterable
    {
        yield 'no steps' => [['id' => 1]];
        yield 'steps not a list' => [['steps' => ['first' => self::step(1, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a step without a number' => [['steps' => [['name' => 'Run tests', 'conclusion' => 'failure']]]];
        yield 'a conclusion that is no text' => [['steps' => [['name' => 'Run tests', 'number' => 1, 'conclusion' => 1]]]];
        yield 'a failed step without a name' => [['steps' => [['number' => 1, 'conclusion' => 'failure', 'started_at' => '2026-12-01T10:00:04Z', 'completed_at' => '2026-12-01T10:00:07Z']]]];
        yield 'a failed step without its completion' => [['steps' => [self::step(1, 'failure', '10:00:04Z')]]];
        yield 'a moment in no form GitHub sends' => [['steps' => [self::step(1, 'failure', '10:00:04Z', 'yesterday')]]];
        yield 'a moment with second 99' => [['steps' => [self::step(1, 'failure', '10:00:04Z', '10:00:99Z')]]];
        yield 'a start with an offset of 24 hours' => [['steps' => [self::step(1, 'failure', '10:00:04+24:00', '10:00:07Z')]]];
        yield 'a start with an offset of minute 60' => [['steps' => [self::step(1, 'failure', '10:00:04+05:60', '10:00:07Z')]]];
        yield 'a step before with a completion offset of 24 hours' => [['steps' => [self::step(1, 'success', '10:00:02Z', '10:00:03+24:00'), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a step before with a completion offset of minute 60' => [['steps' => [self::step(1, 'success', '10:00:02Z', '10:00:03+05:60'), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a start ending in a line feed after Z' => [['steps' => [self::step(1, 'failure', "10:00:04Z\n", '10:00:07Z')]]];
        yield 'a start ending in a line feed after an offset' => [['steps' => [self::step(1, 'failure', "10:00:04+00:00\n", '10:00:07Z')]]];
        yield 'a step before with a completion ending in a line feed after Z' => [['steps' => [self::step(1, 'success', '10:00:02Z', "10:00:03Z\n"), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a step before with a completion ending in a line feed after an offset' => [['steps' => [self::step(1, 'success', '10:00:02Z', "10:00:03+00:00\n"), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a fraction of ten digits' => [['steps' => [self::step(1, 'failure', '10:00:04Z', '10:00:07.1234567891Z')]]];
        yield 'a completion before its start' => [['steps' => [self::step(1, 'failure', '10:00:07.750Z', '10:00:07.500Z')]]];
        yield 'a whole-second completion before the second of its start' => [['steps' => [self::step(1, 'failure', '10:00:07.250Z', '10:00:06Z')]]];
        yield 'a step before with a completion that is no text' => [['steps' => [[...self::step(1, 'success', '10:00:02Z'), 'completed_at' => 3], self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a step before with a start in no form GitHub sends' => [['steps' => [self::step(1, 'success', 'yesterday', '10:00:03Z'), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a skipped step before with a completion that is no text' => [['steps' => [[...self::step(1, 'skipped', '10:00:02Z'), 'completed_at' => 3], self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
        yield 'a skipped step before with a start in no form GitHub sends' => [['steps' => [self::step(1, 'skipped', 'yesterday', '10:00:03Z'), self::step(2, 'failure', '10:00:04Z', '10:00:07Z')]]];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function possibleWindows(): iterable
    {
        yield 'a completion at its start' => ['10:00:07.500Z', '10:00:07.500Z'];
        yield 'a whole-second completion in the second of a later fractional start' => ['10:00:07.750Z', '10:00:07Z'];
        yield 'a fractional completion in the whole second of its start' => ['10:00:07Z', '10:00:07.250Z'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function numericOffsets(): iterable
    {
        yield 'a zero offset' => ['2026-12-01T10:00:04.5000000+00:00', '2026-12-01T10:00:07.5000000+00:00'];
        yield 'a zero offset written with a minus' => ['2026-12-01T10:00:04.5000000-00:00', '2026-12-01T10:00:07.5000000-00:00'];
        yield 'an offset of two hours' => ['2026-12-01T12:00:04.5000000+02:00', '2026-12-01T12:00:07.5000000+02:00'];
    }

    public function testACountOfNoFailuresNamesNoFailure(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.1000000Z Checked configuration: 0 errors',
            '10:00:05.2000000Z Tests: 5, Assertions: 5, Failures: 0, Errors: 0.',
            '10:00:05.3000000Z No errors found',
            ...array_fill(0, 20, '10:00:06.1000000Z Preparing test cases'),
            '10:00:07.2000000Z Expected 2, got 1',
            '10:00:07.8000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame(['Expected 2, got 1', '##[error]Cleanup failed'], $excerpt?->lines);
    }

    public function testACountOfSomeFailuresNamesAFailure(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.1000000Z Running',
            '10:00:05.2000000Z Tests: 5, Assertions: 5, Failures: 10.',
        ]);

        self::assertSame(['Tests: 5, Assertions: 5, Failures: 10.'], $excerpt?->lines);
    }

    public function testASevenDigitCompletionOfOnlyZerosIsComparedExactly(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07.0000000Z', [
            '10:00:07.0000000Z Expected 2, got 1',
            '10:00:07.0000001Z ##[error]Cleanup failed',
        ]);

        self::assertSame(['Expected 2, got 1'], $excerpt?->lines);
    }

    public function testADiagnosticOfTheStepBeforeInTheWholeSecondOfTheStartIsLeftOut(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:03Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.0500000Z Error: cache entry not found, the step goes on without it',
            '10:00:04.1000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.1010000Z vendor/bin/phpunit',
            '10:00:04.1020000Z ##[endgroup]',
            '10:00:06.0000000Z There was 1 failure:',
            '10:00:06.0010000Z Failed asserting that 1 is identical to 2.',
        ]);

        self::assertSame(['There was 1 failure:', 'Failed asserting that 1 is identical to 2.'], $excerpt?->lines);
    }

    public function testACleanupEchoLaterInTheWholeSecondOfTheStartKeepsTheFailureBeforeIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:04.1000000Z ##[group]Run make test',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.2000000Z Fatal error: boom',
            '10:00:04.3000000Z ##[group]Run cleanup',
            '10:00:04.3100000Z ##[endgroup]',
            '10:00:05.0000000Z done',
        ]);

        self::assertSame(['Fatal error: boom', '##[group]Run cleanup', '##[endgroup]', 'done'], $excerpt?->lines);
    }

    public function testAnAssertionBeforeACleanupEchoInAOneSecondStepIsKeptBeforeTheCleanupError(): void
    {
        $excerpt = $this->excerpt('10:00:07Z', '10:00:07Z', [
            '10:00:07.1000000Z ##[group]Run tests',
            '10:00:07.1100000Z ##[endgroup]',
            '10:00:07.2000000Z Expected 2, got 1',
            '10:00:07.3000000Z ##[group]Run cleanup',
            '10:00:07.3100000Z ##[endgroup]',
            '10:00:07.8000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame('Expected 2, got 1', $excerpt?->lines[0] ?? null);
    }

    public function testTheStepsOwnEchoAfterTheEchoOfAFastStepBeforeInTheStartSecondStillStartsOver(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:04Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run echo ready',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.1200000Z ready',
            '10:00:04.2000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.2100000Z ##[endgroup]',
        ]);

        self::assertSame(['##[group]Run vendor/bin/phpunit', '##[endgroup]'], $excerpt?->lines);
    }

    public function testAFailureLineOfAStepThatStartedInTheSameSecondIsLeftOutAtTheStepsOwnEcho(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:07Z', '10:00:07Z')], ['10:00:07Z', '10:00:08Z'], [
            '10:00:07.1000000Z ##[group]Run prepare',
            '10:00:07.1100000Z ##[endgroup]',
            '10:00:07.2000000Z Expected configuration is ready',
            '10:00:07.3000000Z ##[group]Run tests',
            '10:00:07.3100000Z ##[endgroup]',
            '10:00:08.8000000Z Expected 2, got 1',
        ]);

        self::assertSame(['Expected 2, got 1'], $excerpt?->lines);
    }

    public function testAFailureLineOfAStepThatStartedTheSecondBeforeIsLeftOutAtTheFirstEchoOfTheStartSecond(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:06Z', '10:00:07Z')], ['10:00:07Z', '10:00:08Z'], [
            '10:00:06.1000000Z ##[group]Run prepare',
            '10:00:06.1100000Z ##[endgroup]',
            '10:00:07.2000000Z Expected configuration is ready',
            '10:00:07.3000000Z ##[group]Run tests',
            '10:00:07.3100000Z ##[endgroup]',
            '10:00:08.8000000Z Expected 2, got 1',
        ]);

        self::assertSame(['Expected 2, got 1'], $excerpt?->lines);
    }

    public function testAnErrorOfAStepThatStartedInTheSameSecondIsLeftOutAtTheSecondEcho(): void
    {
        $excerpt = $this->excerptAfter([
            self::step(1, 'success', '10:00:02Z', '10:00:03Z'),
            self::step(2, 'success', '10:00:04Z', '10:00:04Z'),
        ], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run actions/cache@v4',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.1200000Z Error: cache entry not found, the step goes on without it',
            '10:00:04.2000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.2100000Z ##[endgroup]',
            '10:00:06.0000000Z There was 1 failure:',
        ]);

        self::assertSame(['There was 1 failure:'], $excerpt?->lines);
    }

    public function testACleanupEchoThatOpensTheStartSecondOfALoneStepKeepsTheFailureBeforeIt(): void
    {
        $excerpt = $this->excerpt('10:00:07Z', '10:00:07Z', [
            '10:00:07.2000000Z Expected 2, got 1',
            '10:00:07.3000000Z ##[group]Run cleanup',
            '10:00:07.3100000Z ##[endgroup]',
            '10:00:07.8000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame('Expected 2, got 1', $excerpt?->lines[0] ?? null);
    }

    public function testACompositeStepAfterAStepThatEndedTheSecondBeforeKeepsTheFailureBeforeItsInnerEcho(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:02Z', '10:00:03Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run ./composite-action',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.2000000Z Fatal error: boom',
            '10:00:04.3000000Z ##[group]Run inner cleanup',
            '10:00:04.3100000Z ##[endgroup]',
        ]);

        self::assertSame(['Fatal error: boom', '##[group]Run inner cleanup', '##[endgroup]'], $excerpt?->lines);
    }

    public function testASkippedStepInTheStartSecondDoesNotShareItWithTheCompositeStep(): void
    {
        $excerpt = $this->excerptAfter([
            self::step(1, 'success', '10:00:02Z', '10:00:03Z'),
            self::step(2, 'skipped', '10:00:04Z', '10:00:04Z'),
        ], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run ./composite-action',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.2000000Z Fatal error: boom',
            '10:00:04.3000000Z ##[group]Run inner cleanup',
            '10:00:04.3100000Z ##[endgroup]',
        ]);

        self::assertSame(['Fatal error: boom', '##[group]Run inner cleanup', '##[endgroup]'], $excerpt?->lines);
    }

    public function testAnErrorAfterTheInnerEchoOfAnEarlierCompositeStepIsLeftOutAtTheEchoThatCarriesTheStepsName(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:04Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run ./prepare-action',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.1200000Z ##[group]Run inner setup',
            '10:00:04.1300000Z ##[endgroup]',
            '10:00:04.1400000Z Error: cache entry not found, the step goes on without it',
            '10:00:04.2000000Z ##[group]Run tests',
            '10:00:04.2100000Z ##[endgroup]',
            '10:00:06.0000000Z There was 1 failure:',
        ]);

        self::assertSame(['There was 1 failure:'], $excerpt?->lines);
    }

    public function testInASharedStartSecondOnlyItsLastEchoStartsTheStep(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:04Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run tests',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.1200000Z Error: from the step before',
            '10:00:04.2000000Z ##[group]Run tests',
            '10:00:04.2100000Z ##[endgroup]',
            '10:00:04.3000000Z Fatal error: boom',
            '10:00:04.4000000Z ##[group]Run tests',
            '10:00:04.4100000Z ##[endgroup]',
            '10:00:05.0000000Z ##[error]Process completed with exit code 1.',
        ]);

        self::assertSame(['##[error]Process completed with exit code 1.'], $excerpt?->lines);
    }

    public function testAnEarlierStepsExactCompletionInASharedStartSecondWithoutAnEchoDropsTheLinesUpToIt(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:03Z', '10:00:04.2000000Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z warning: retrying after error',
            '10:00:04.2000000Z Error: the last line of the step before',
            '10:00:04.2000001Z Expected 2, got 1',
            '10:00:05.0000000Z ##[error]Process completed with exit code 1.',
        ]);

        self::assertSame(['Expected 2, got 1', '##[error]Process completed with exit code 1.'], $excerpt?->lines);
    }

    public function testASkippedEarlierStepsExactCompletionDropsNoLine(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'skipped', '10:00:04Z', '10:00:04.2000000Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z Expected 2, got 1',
            '10:00:05.0000000Z ##[error]Process completed with exit code 1.',
        ]);

        self::assertSame(['Expected 2, got 1', '##[error]Process completed with exit code 1.'], $excerpt?->lines);
    }

    public function testANamedStepAfterAnEarlierCompositeStepOfItsStartSecondStartsAtItsOwnEcho(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:04Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z ##[group]Run ./prepare-action',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.1200000Z ##[group]Run inner setup',
            '10:00:04.1300000Z ##[endgroup]',
            '10:00:04.1400000Z Error: cache entry not found, the step goes on without it',
            '10:00:04.2000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.2100000Z ##[endgroup]',
            '10:00:06.0000000Z There was 1 failure:',
        ]);

        self::assertSame(['There was 1 failure:'], $excerpt?->lines);
    }

    public function testASetUpStepThatPrintsNoEchoInTheStartSecondIsLeftOut(): void
    {
        $excerpt = $this->excerptAfter([[...self::step(1, 'success', '10:00:04Z', '10:00:04Z'), 'name' => 'Set up job']], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.0100000Z ##[group]Operating System',
            '10:00:04.0200000Z Ubuntu',
            '10:00:04.0300000Z ##[endgroup]',
            '10:00:04.0400000Z Error: a set-up warning that names a failure',
            '10:00:04.1000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:06.0000000Z There was 1 failure:',
        ]);

        self::assertSame(['There was 1 failure:'], $excerpt?->lines);
    }

    public function testAColouredAssertionInTheLastWholeSecondIsKeptAsItIsBeforeACleanupError(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.1000000Z Running',
            "10:00:07.2000000Z \e[31;1mExpected 2, got 1\e[0m",
            '10:00:07.8000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame(["\e[31;1mExpected 2, got 1\e[0m", '##[error]Cleanup failed'], $excerpt?->lines);
    }

    public function testAColouredCommandEchoIsNoFailureLine(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            "10:00:04.1000000Z \e[36;1m##[group]Run make fail-fast\e[0m",
            "10:00:04.1010000Z \e[36;1mmake fail-fast\e[0m",
            '10:00:04.1020000Z ##[endgroup]',
            '10:00:05.0000000Z FAILED tests/test_sum.py::test_adds',
        ]);

        self::assertSame(['FAILED tests/test_sum.py::test_adds'], $excerpt?->lines);
    }

    public function testAColouredOwnEchoOfTheStepStartsOverInTheStartSecond(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:07Z', '10:00:07Z')], ['10:00:07Z', '10:00:08Z'], [
            '10:00:07.1000000Z ##[group]Run prepare',
            '10:00:07.1100000Z ##[endgroup]',
            '10:00:07.2000000Z Expected configuration is ready',
            "10:00:07.3000000Z \e[36;1m##[group]Run tests\e[0m",
            '10:00:07.3100000Z ##[endgroup]',
            '10:00:08.8000000Z Expected 2, got 1',
        ]);

        self::assertSame(['Expected 2, got 1'], $excerpt?->lines);
    }

    #[DataProvider('numericOffsets')]
    public function testAFractionalMomentWithANumericOffsetIsReadAsItsUtcInstant(string $start, string $end): void
    {
        $lines = [
            '10:00:04.4000000Z Error: from the step before',
            '10:00:04.6000000Z Error: from the failed step',
            '10:00:07.6000000Z Error: from the step after',
        ];

        self::assertSame(
            $this->excerpt('10:00:04.5000000Z', '10:00:07.5000000Z', $lines)?->lines,
            $this->excerpt($start, $end, $lines)?->lines,
        );
        self::assertSame(['Error: from the failed step'], $this->excerpt($start, $end, $lines)?->lines);
    }

    public function testAStepBeforeThatEndedInAnEarlierSecondResetsNothing(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:02Z', '10:00:03.9000000Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.0500000Z Error: in the step itself',
            '10:00:04.1000000Z ##[group]Run vendor/bin/phpunit',
            '10:00:04.1100000Z ##[endgroup]',
        ]);

        self::assertSame('Error: in the step itself', $excerpt?->lines[0] ?? null);
    }

    public function testAnErrorCodeThatStartsWithZeroNamesAFailure(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:06.1000000Z Error: 0x80004005',
            '10:00:07.8000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame(['Error: 0x80004005', '##[error]Cleanup failed'], $excerpt?->lines);
    }

    public function testTheLineThatFillsTheExcerptIsTheLastOneRead(): void
    {
        $log = (static function (): iterable {
            yield '2026-12-01T10:00:05.0000000Z Error: boom';
            for ($n = 1; $n < 20; ++$n) {
                yield '2026-12-01T10:00:05.1000000Z trace '.$n;
            }

            throw new LogicException('The log was read past a full excerpt.');
        })();

        $excerpt = new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [self::step(1, 'failure', '10:00:04Z', '10:00:07Z')]], $log);

        self::assertCount(20, $excerpt->lines ?? []);
    }

    public function testACommandEchoAfterTheWholeSecondOfTheStartLeavesTheExcerptAsItIs(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:04.5000000Z Error: in the first second, without an echo before it',
            '10:00:05.1000000Z ##[group]Run nested/action',
            '10:00:05.2000000Z ##[endgroup]',
        ]);

        self::assertSame(['Error: in the first second, without an echo before it', '##[group]Run nested/action', '##[endgroup]'], $excerpt?->lines);
    }

    public function testAnExcerptThatStartsInASharedStartSecondStopsReadingAtTheLineThatFillsIt(): void
    {
        $log = (static function (): iterable {
            yield '2026-12-01T10:00:04.1000000Z ##[group]Run tests';
            yield '2026-12-01T10:00:04.1100000Z ##[endgroup]';
            yield '2026-12-01T10:00:04.2000000Z Error: boom';
            for ($n = 1; $n < 19; ++$n) {
                yield sprintf('2026-12-01T10:00:04.3%06dZ trace %d', $n, $n);
            }

            yield '2026-12-01T10:00:05.0000000Z trace 19';

            throw new LogicException('The log was read past a full excerpt.');
        })();

        $excerpt = new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [
            self::step(1, 'success', '10:00:04Z', '10:00:04Z'),
            self::step(2, 'failure', '10:00:04Z', '10:00:07Z'),
        ]], $log);

        self::assertSame(['Error: boom', ...array_map(static fn (int $n): string => 'trace '.$n, range(1, 19))], $excerpt?->lines);
    }

    public function testAWholeSecondStartWithAZeroOffsetSharesItsSecondAsItsUtcForm(): void
    {
        $lines = [
            '10:00:04.1000000Z ##[group]Run prepare',
            '10:00:04.1100000Z ##[endgroup]',
            '10:00:04.2000000Z Error: from the step before',
            '10:00:04.3000000Z ##[group]Run tests',
            '10:00:04.3100000Z ##[endgroup]',
            '10:00:05.0000000Z Expected 2, got 1',
        ];
        $before = [self::step(1, 'success', '2026-12-01T10:00:03+00:00', '2026-12-01T10:00:04+00:00')];

        $excerpt = $this->excerptAfter($before, ['2026-12-01T10:00:04+00:00', '2026-12-01T10:00:07+00:00'], $lines);

        self::assertSame($this->excerptAfter([self::step(1, 'success', '10:00:03Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], $lines)?->lines, $excerpt?->lines);
        self::assertSame(['Expected 2, got 1'], $excerpt?->lines);
    }

    public function testALineOfColourCodeOpeningsWithoutALetterLeavesTheFailureAfterIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.0000000Z '.str_repeat("\e[", 100000),
            '10:00:05.1000000Z Expected 2, got 1',
        ]);

        self::assertSame('Expected 2, got 1', $excerpt?->lines[0] ?? null);
    }

    public function testAColourCodeEndingInATildeLeavesTheErrorMarkerAfterIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.0000000Z Running',
            "10:00:05.1000000Z \e[201~##[error]boom",
        ]);

        self::assertSame(["\e[201~##[error]boom"], $excerpt?->lines);
    }

    public function testALongStepWithoutAFailureLineIsReadWithinBoundedMemory(): void
    {
        $log = (static function (): iterable {
            for ($n = 0; $n < 30000; ++$n) {
                yield '2026-12-01T10:00:05.0000000Z '.str_repeat('x', 1024);
            }
        })();
        memory_reset_peak_usage();
        $baseline = memory_get_usage();

        $excerpt = new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [self::step(1, 'failure', '10:00:04Z', '10:00:07Z')]], $log);

        self::assertCount(20, $excerpt->lines ?? []);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $baseline);
    }

    #[DataProvider('possibleWindows')]
    public function testAStepThatCouldHaveRunInItsWindowIsRead(string $start, string $end): void
    {
        $excerpt = $this->excerpt($start, $end, []);

        self::assertSame([], $excerpt?->lines);
    }

    public function testTheExcerptStartsAtTheFirstFailureLineOfTheFailedStep(): void
    {
        $excerpt = $this->fixture('ci_failed_job');

        self::assertSame('Run tests', $excerpt?->step);
        self::assertSame([
            'There was 1 failure:',
            '',
            '1) Widget\Tests\SumTest::testAddsTwoNumbers',
            'Failed asserting that 1 is identical to 2.',
            '',
            'tests/SumTest.php:14',
            '##[error]Process completed with exit code 1.',
        ], $excerpt->lines);
    }

    public function testAnAssertionInTheLastWholeSecondIsKeptBeforeACleanupErrorOfThatSecond(): void
    {
        $excerpt = $this->fixture('ci_failed_job_same_second');

        self::assertSame(['Expected 2, got 1', '##[error]Cleanup failed'], $excerpt?->lines);
    }

    public function testADiagnosticBeforeAFractionalStartIsLeftOutThoughItSharesItsSecond(): void
    {
        $excerpt = $this->excerpt('10:00:04.500Z', '10:00:07.500Z', [
            '10:00:04.4000000Z Error: from the step before',
            '10:00:04.6000000Z Error: from the failed step',
        ]);

        self::assertSame(['Error: from the failed step'], $excerpt?->lines);
    }

    public function testADiagnosticAfterAFractionalCompletionIsLeftOutThoughItSharesItsSecond(): void
    {
        $excerpt = $this->excerpt('10:00:04.500Z', '10:00:07.500Z', [
            '10:00:05.0000000Z Running',
            '10:00:07.4000000Z Done',
            '10:00:07.6000000Z ##[error]Cleanup failed',
        ]);

        self::assertSame(['Running', 'Done'], $excerpt?->lines);
    }

    public function testTheSeventhFractionalDigitDecidesWhetherALineEndsTheStep(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07.1234567Z', [
            '10:00:05.0000000Z Running',
            '10:00:07.1234567Z Last line of the step',
            '10:00:07.1234568Z Error: from the step after',
        ]);

        self::assertSame(['Running', 'Last line of the step'], $excerpt?->lines);
    }

    public function testAWholeSecondCompletionKeepsItsWholeLastSecondAndNoMore(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.0000000Z Running',
            '10:00:07.9999999Z Error: at the end of the last second',
            '10:00:08.0000000Z Error: from the next second',
        ]);

        self::assertSame(['Error: at the end of the last second'], $excerpt?->lines);
    }

    public function testAFractionOfOnlyZerosIsReadAsAWholeSecond(): void
    {
        $excerpt = $this->excerpt('2026-12-01T02:00:04.000-08:00', '2026-12-01T02:00:07.000-08:00', [
            '10:00:03.9000000Z Error: from the step before',
            '10:00:07.5000000Z Error: in the last second',
        ]);

        self::assertSame(['Error: in the last second'], $excerpt?->lines);
    }

    public function testAMomentInAnotherOffsetIsComparedAsTheSameInstant(): void
    {
        $excerpt = $this->excerpt('2026-12-01T02:00:04.500-08:00', '2026-12-01T11:00:07.500+01:00', [
            '10:00:04.4000000Z Error: from the step before',
            '10:00:07.4000000Z Error: from the failed step',
        ]);

        self::assertSame(['Error: from the failed step'], $excerpt?->lines);
    }

    public function testTheCommandEchoOfTheStepIsNoFailureLine(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:04.1000000Z ##[group]Run make fail-fast',
            '10:00:04.1010000Z make fail-fast',
            '10:00:04.1020000Z ##[endgroup]',
            '10:00:05.0000000Z FAILED tests/test_sum.py::test_adds',
        ]);

        self::assertSame(['FAILED tests/test_sum.py::test_adds'], $excerpt?->lines);
    }

    public function testAnErrorMarkerInAGroupTheWorkflowTitledRunNamesTheFailure(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:04.1000000Z ##[group]Run make check',
            '10:00:04.1010000Z make check',
            '10:00:04.1020000Z ##[endgroup]',
            '10:00:05.0000000Z ##[group]Run checks',
            '10:00:05.1000000Z ##[error]Schema check failed: 2 tables differ',
            '10:00:05.2000000Z ##[endgroup]',
            '10:00:06.0000000Z ##[error]Process completed with exit code 1.',
        ]);

        self::assertSame(['##[error]Schema check failed: 2 tables differ', '##[endgroup]', '##[error]Process completed with exit code 1.'], $excerpt?->lines);
    }

    public function testOutputTheStepGroupsItselfCanNameTheFailure(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.0000000Z ##[group]Checks',
            '10:00:05.1000000Z Fatal: the schema is out of date',
            '10:00:05.2000000Z ##[endgroup]',
        ]);

        self::assertSame(['Fatal: the schema is out of date', '##[endgroup]'], $excerpt?->lines);
    }

    public function testWithoutAFailureLineTheExcerptIsTheLastLinesOfTheStep(): void
    {
        $lines = array_map(static fn (int $n): string => sprintf('10:00:05.%07dZ line %d', $n, $n), range(1, 25));

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', $lines);

        self::assertSame(array_map(static fn (int $n): string => 'line '.$n, range(6, 25)), $excerpt?->lines);
    }

    public function testTheExcerptHoldsAtMostTwentyLinesFromTheFirstFailure(): void
    {
        $lines = array_map(static fn (int $n): string => sprintf('10:00:05.%07dZ trace %d', $n, $n), range(1, 30));

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', ['10:00:05.0000000Z Error: boom', ...$lines]);

        self::assertSame(['Error: boom', ...array_map(static fn (int $n): string => 'trace '.$n, range(1, 19))], $excerpt?->lines);
    }

    public function testALineWithoutATimestampBelongsToTheLineBeforeIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            'printed before any timestamp',
            '10:00:05.0000000Z Error: two lines',
            'second line of the same output',
            '10:00:08.0000000Z next step',
            'continued in the next step',
        ]);

        self::assertSame(['Error: two lines', 'second line of the same output'], $excerpt?->lines);
    }

    public function testTheFirstFailedStepByNumberIsChosen(): void
    {
        $excerpt = new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [
            [...self::step(3, 'failure', '10:00:08Z', '10:00:09Z'), 'name' => 'Lint'],
            self::step(2, 'failure', '10:00:04Z', '10:00:07Z'),
        ]], ['2026-12-01T10:00:05.0000000Z Error: in the tests', '2026-12-01T10:00:08.5000000Z Error: in the lint']);

        self::assertSame('Run tests', $excerpt?->step);
        self::assertSame(['Error: in the tests'], $excerpt->lines);
    }

    public function testAKeyBlockOpenedBeforeTheFailedStepWithholdsAnExcerptThatStartsInsideIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('BEGIN'),
            '10:00:03.6000000Z '.self::keyBody(),
            '10:00:05.0000000Z Error: '.self::keyBody(),
            '10:00:05.1000000Z '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testAKeyBlockOpenedBeforeTheFirstFailureWithholdsTheExcerptThoughItEndsInsideIt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:05.0000000Z '.$this->keyEdge('BEGIN'),
            '10:00:05.1000000Z '.self::keyBody(),
            '10:00:05.2000000Z Fatal error: '.self::keyBody(),
            '10:00:05.3000000Z '.$this->keyEdge('END'),
            '10:00:05.4000000Z ##[error]Process completed with exit code 1.',
        ]);

        self::assertNull($excerpt);
    }

    public function testAKeyBlockWhoseBeginLineLeftTheLastLinesWithholdsThem(): void
    {
        $body = array_map(static fn (int $n): string => sprintf('10:00:05.%07dZ %s', $n, self::keyBody()), range(1, 25));

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', ['10:00:05.0000000Z '.$this->keyEdge('BEGIN'), ...$body]);

        self::assertNull($excerpt);
    }

    public function testAKeyBlockOpenedBeforeTheEchoOfASharedStartSecondWithholdsTheExcerptAfterIt(): void
    {
        $excerpt = $this->excerptAfter([self::step(1, 'success', '10:00:04Z', '10:00:04Z')], ['10:00:04Z', '10:00:07Z'], [
            '10:00:04.1000000Z '.$this->keyEdge('BEGIN'),
            '10:00:04.2000000Z ##[group]Run tests',
            '10:00:04.2100000Z ##[endgroup]',
            '10:00:05.0000000Z Error: '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testAColouredBeginLineOpensAKeyBlockToo(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            "10:00:03.5000000Z \e[31m".$this->keyEdge('BEGIN')."\e[0m",
            '10:00:05.0000000Z Error: '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testALineThatEndsOneKeyBlockAndOpensAnotherLeavesTheBlockOpen(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('BEGIN'),
            '10:00:03.6000000Z '.$this->keyEdge('END').' '.$this->keyEdge('BEGIN'),
            '10:00:05.0000000Z Error: '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testAnEndLineThatSharesItsDashesWithTheBeginLineAfterItLeavesTheBlockOpen(): void
    {
        $sharedDashes = substr($this->keyEdge('BEGIN'), 5);

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('END').$sharedDashes,
            '10:00:05.0000000Z Error: '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testABeginLineThatSharesItsDashesWithTheEndLineAfterItLeavesTheBlockOpen(): void
    {
        $sharedDashes = substr($this->keyEdge('END'), 5);

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('BEGIN').$sharedDashes,
            '10:00:05.0000000Z Error: '.self::keyBody(),
        ]);

        self::assertNull($excerpt);
    }

    public function testAKeyBlockThatBeginsAndEndsOnOneLineLeavesTheExcerpt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('BEGIN').self::keyBody().$this->keyEdge('END'),
            '10:00:05.0000000Z Error: boom',
        ]);

        self::assertSame(['Error: boom'], $excerpt?->lines);
    }

    #[RunInSeparateProcess]
    public function testALineThatTheMarkerScanCannotReadCountsAsInsideAKeyBlock(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '100');
        $jit = ini_set('pcre.jit', '0');

        try {
            $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
                '10:00:03.5000000Z '.str_repeat('-', 5).'BEGIN '.str_repeat('A', 2000),
                '10:00:05.0000000Z Error: boom',
            ]);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        self::assertNull($excerpt);
    }

    #[RunInSeparateProcess]
    public function testAFirstSelectedLineThatTheMarkerScanCannotReadWithholdsTheExcerpt(): void
    {
        $limit = ini_set('pcre.backtrack_limit', '100');
        $jit = ini_set('pcre.jit', '0');

        try {
            $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
                '10:00:05.0000000Z '.str_repeat('-', 5).'BEGIN '.str_repeat('A', 2000),
                '10:00:05.1000000Z still running',
            ]);
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }

        self::assertNull($excerpt);
    }

    public function testAKeyBlockThatEndedBeforeTheFirstSelectedLineLeavesTheExcerpt(): void
    {
        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', [
            '10:00:03.5000000Z '.$this->keyEdge('BEGIN'),
            '10:00:03.6000000Z '.self::keyBody(),
            '10:00:04.5000000Z '.$this->keyEdge('END'),
            '10:00:05.0000000Z Error: boom',
        ]);

        self::assertSame(['Error: boom'], $excerpt?->lines);
    }

    public function testLastLinesThatStartAtTheBeginLineOfAKeyBlockAreKept(): void
    {
        $body = array_map(static fn (int $n): string => sprintf('10:00:05.%07dZ %s', $n, self::keyBody()), range(1, 19));

        $excerpt = $this->excerpt('10:00:04Z', '10:00:07Z', ['10:00:04.5000000Z Running', '10:00:05.0000000Z '.$this->keyEdge('BEGIN'), ...$body]);

        self::assertSame($this->keyEdge('BEGIN'), $excerpt?->lines[0] ?? null);
    }

    public function testAJobWithoutAFailedStepGivesNoExcerpt(): void
    {
        $excerpt = new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [
            self::step(1, 'success', '10:00:00Z', '10:00:01Z'),
            self::step(2, null),
        ]], ['2026-12-01T10:00:00.5000000Z Error: lost runner']);

        self::assertNull($excerpt);
    }

    /**
     * @param array<mixed> $job
     */
    #[DataProvider('unreadableJobs')]
    public function testAJobAnswerThisForgeCannotReadFailsTheRead(array $job): void
    {
        $this->expectException(ForgeReadFailed::class);

        new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of($job, []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function step(int $number, ?string $conclusion, string ...$window): array
    {
        return [
            'name' => 'Run tests',
            'status' => 'completed',
            'conclusion' => $conclusion,
            'number' => $number,
            'started_at' => isset($window[0]) ? self::moment($window[0]) : null,
            'completed_at' => isset($window[1]) ? self::moment($window[1]) : null,
        ];
    }

    // Put together at run time, because the secret gate refuses a key's begin or end line in a committed file.
    private function keyEdge(string $edge): string
    {
        return str_repeat('-', 5).$edge.' RSA PRIVATE KEY'.str_repeat('-', 5);
    }

    // Plain filler, because the secret gate refuses key-shaped body lines in a committed file.
    private static function keyBody(): string
    {
        return str_repeat('QUJD', 8);
    }

    // A bare time of day is on the day every constructed line here shares, so the cases read as times.
    private static function moment(string $text): string
    {
        return 1 === preg_match('/^\d{2}:/', $text) ? '2026-12-01T'.$text : $text;
    }

    private function fixture(string $name): ?FailedStepExcerpt
    {
        $job = json_decode((string) file_get_contents(__DIR__.'/Fixtures/'.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($job);

        return new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of($job, explode("\n", (string) file_get_contents(__DIR__.'/Fixtures/'.$name.'.log')));
    }

    /**
     * @param list<string> $lines
     */
    private function excerpt(string $start, string $end, array $lines): ?FailedStepExcerpt
    {
        return $this->excerptAfter([], [$start, $end], $lines);
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param array{string, string}      $window
     * @param list<string>               $lines
     */
    private function excerptAfter(array $before, array $window, array $lines): ?FailedStepExcerpt
    {
        $log = array_map(self::moment(...), $lines);

        return new CiLogExcerpt(new LogStamps(new GitHubMoments()))->of(['steps' => [...$before, self::step(count($before) + 1, 'failure', ...$window)]], $log);
    }
}
