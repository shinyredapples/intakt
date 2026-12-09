<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use DateTimeImmutable;
use Intakt\Plugin\GitHubForge\Domain\CiLogExcerpt;
use Intakt\Plugin\GitHubForge\Domain\FailedStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiLogExcerpt::class)]
#[UsesClass(FailedStep::class)]
final class CiLogExcerptTest extends TestCase
{
    private const string STEPS = "2026-12-06T10:00:01.1234567Z ##[group]Run ./scripts/test.sh\n2026-12-06T10:00:02.5Z \e[31mFAILED\e[0m tests/OneTest.php\n2026-12-06T10:00:02.9Z   at line 4\n2026-12-06T10:00:05.0Z Post job cleanup.\n2026-12-06T10:00:05.1Z ##[error]The cleanup failed.\n";

    public function testTheLinesThatNameTheFailureAreKeptWithoutTimestampsOrColours(): void
    {
        $excerpt = new CiLogExcerpt();

        self::assertSame(['FAILED tests/OneTest.php', '##[error]The cleanup failed.'], $excerpt->failingOf($excerpt->stepLinesOf(self::STEPS, null)));
    }

    public function testOnlyTheLinesWrittenWhileTheFailedStepRanAreItsLines(): void
    {
        $step = new FailedStep('Run tests', new DateTimeImmutable('2026-12-06T10:00:01Z'), new DateTimeImmutable('2026-12-06T10:00:03Z'));

        self::assertSame(['##[group]Run ./scripts/test.sh', 'FAILED tests/OneTest.php', '  at line 4'], new CiLogExcerpt()->stepLinesOf(self::STEPS, $step));
    }

    public function testALineWithoutItsOwnMomentBelongsToTheStepOfTheLineBeforeIt(): void
    {
        $step = new FailedStep('Run tests', new DateTimeImmutable('2026-12-06T10:00:02Z'), new DateTimeImmutable('2026-12-06T10:00:02Z'));

        self::assertSame(['error: one', 'continued'], new CiLogExcerpt()->stepLinesOf("2026-12-06T10:00:01Z before\n2026-12-06T10:00:02Z error: one\ncontinued\n2026-12-06T10:00:03Z after", $step));
    }

    public function testACleanupErrorLaterInTheStepsLastWholeSecondDoesNotReplaceTheStepsFailure(): void
    {
        $step = new FailedStep('Tests', new DateTimeImmutable('2026-12-06T10:00:01Z'), new DateTimeImmutable('2026-12-06T10:00:02Z'));
        $excerpt = new CiLogExcerpt();
        $log = "2026-12-06T10:00:02.1Z Expected 2, got 1\n2026-12-06T10:00:02.9Z ##[error]Cleanup failed\n";

        self::assertSame(['Expected 2, got 1'], $excerpt->failingOf($excerpt->stepLinesOf($log, $step)));
    }

    public function testTheStepsFirstFailingLineStaysTheOnlyOneWhenCleanupFailsInItsLastWholeSecond(): void
    {
        $step = new FailedStep('Tests', new DateTimeImmutable('2026-12-06T10:00:01Z'), new DateTimeImmutable('2026-12-06T10:00:02Z'));
        $excerpt = new CiLogExcerpt();
        $log = "2026-12-06T10:00:01.5Z FAILED tests/OneTest.php\n2026-12-06T10:00:02.1Z   at line 4\n2026-12-06T10:00:02.8Z ##[error]Cleanup failed\n2026-12-06T10:00:02.9Z after the cleanup\n";

        self::assertSame(['FAILED tests/OneTest.php', '  at line 4'], $excerpt->stepLinesOf($log, $step));
    }

    public function testASubSecondStepEndLeavesOutTheLinesWrittenAfterItInTheSameSecond(): void
    {
        $step = new FailedStep('Tests', new DateTimeImmutable('2026-12-06T10:00:01Z'), new DateTimeImmutable('2026-12-06T10:00:02.5Z'));

        self::assertSame(['error: one'], new CiLogExcerpt()->stepLinesOf("2026-12-06T10:00:02.4Z error: one\n2026-12-06T10:00:02.6Z cleanup output\n", $step));
    }

    public function testAStepWithoutMomentsKeepsTheWholeLog(): void
    {
        self::assertCount(5, new CiLogExcerpt()->stepLinesOf(trim(self::STEPS), new FailedStep('Run tests', null, null)));
    }

    public function testWithoutAFailureLineTheLastLinesAreKept(): void
    {
        $lines = new CiLogExcerpt()->failingOf(array_map(static fn (int $line): string => 'line '.$line, range(1, CiLogExcerpt::MAX_LINES + 5)));

        self::assertSame([CiLogExcerpt::MAX_LINES, 'line 6', 'line '.(CiLogExcerpt::MAX_LINES + 5)], [count($lines), $lines[0], array_last($lines)]);
    }

    public function testOnlyTheLastFailureLinesUpToTheLimitAreKept(): void
    {
        self::assertSame('error 2', new CiLogExcerpt()->failingOf(array_map(static fn (int $line): string => 'error '.$line, range(1, CiLogExcerpt::MAX_LINES + 1)))[0]);
    }

    public function testControlCharactersAndTerminalTitlesAreStrippedAndTabsKept(): void
    {
        self::assertSame("error\tin step", new CiLogExcerpt()->cleaned("\e]0;title\x07error\tin\x01 step\u{0085}\x00"));
    }

    public function testCleaningKeepsALongLineWholeAndReplacesBrokenBytes(): void
    {
        $cleaned = new CiLogExcerpt()->cleaned(str_repeat('é', CiLogExcerpt::MAX_LINE_CHARACTERS + 10)."\xff");

        self::assertSame([CiLogExcerpt::MAX_LINE_CHARACTERS + 11, true], [mb_strlen($cleaned), mb_check_encoding($cleaned, 'UTF-8')]);
    }

    public function testALongLineIsCutAtTheLineLimit(): void
    {
        $excerpt = new CiLogExcerpt();

        self::assertSame([CiLogExcerpt::MAX_LINE_CHARACTERS, CiLogExcerpt::MAX_LINE_CHARACTERS], [mb_strlen($excerpt->cut(str_repeat('é', CiLogExcerpt::MAX_LINE_CHARACTERS + 1))), mb_strlen($excerpt->cut(str_repeat('é', CiLogExcerpt::MAX_LINE_CHARACTERS)))]);
    }

    public function testAPrivateKeyHeaderIsFoundEvenWithATerminalSequenceInsideIt(): void
    {
        $excerpt = new CiLogExcerpt();
        // Built at run time, so the repository holds no key-shaped text.
        $fence = '-----';

        self::assertSame([true, true, false], [
            $excerpt->namesAPrivateKey("2026-12-06T10:00:01Z {$fence}BEGIN RSA PRIVATE KEY{$fence}\nAb3Ab3\n"),
            $excerpt->namesAPrivateKey("{$fence}BEGIN OPENSSH PRIVATE\e[0m KEY{$fence}\n"),
            $excerpt->namesAPrivateKey("error: the public key did not match\n"),
        ]);
    }

    public function testAnEmptyLogHasNoLines(): void
    {
        $excerpt = new CiLogExcerpt();

        self::assertSame([], $excerpt->failingOf($excerpt->stepLinesOf("\n  \n", null)));
    }
}
