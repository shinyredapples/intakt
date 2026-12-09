<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Domain\CiLogExcerpt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiLogExcerpt::class)]
final class CiLogExcerptTest extends TestCase
{
    public function testTheLinesThatNameTheFailureAreKeptWithoutTimestampsOrColours(): void
    {
        $log = "2026-12-06T10:00:01.1234567Z Installing\n2026-12-06T10:00:02.1Z \e[31mFAILED\e[0m tests/OneTest.php\n2026-12-06T10:00:03Z Done\n";

        self::assertSame(['FAILED tests/OneTest.php'], new CiLogExcerpt()->linesOf($log));
    }

    public function testWithoutAFailureLineTheLastLinesAreKept(): void
    {
        $log = implode("\n", array_map(static fn (int $line): string => 'line '.$line, range(1, CiLogExcerpt::MAX_LINES + 5)));

        $lines = new CiLogExcerpt()->linesOf($log);

        self::assertSame([CiLogExcerpt::MAX_LINES, 'line 6', 'line '.(CiLogExcerpt::MAX_LINES + 5)], [count($lines), $lines[0], array_last($lines)]);
    }

    public function testOnlyTheLastFailureLinesUpToTheLimitAreKept(): void
    {
        $log = implode("\n", array_map(static fn (int $line): string => 'error '.$line, range(1, CiLogExcerpt::MAX_LINES + 1)));

        self::assertSame('error 2', new CiLogExcerpt()->linesOf($log)[0]);
    }

    public function testControlCharactersAndTerminalTitlesAreStrippedAndTabsKept(): void
    {
        self::assertSame("error\tin step", new CiLogExcerpt()->cleaned("\e]0;title\x07error\tin\x01 step\u{0085}\x00"));
    }

    public function testALongLineIsCutAtTheLineLimitAndBrokenBytesAreReplaced(): void
    {
        $cleaned = new CiLogExcerpt()->cleaned(str_repeat('é', CiLogExcerpt::MAX_LINE_CHARACTERS + 10)."\xff");

        self::assertSame([CiLogExcerpt::MAX_LINE_CHARACTERS, true], [mb_strlen($cleaned), mb_check_encoding($cleaned, 'UTF-8')]);
    }

    public function testAnEmptyLogHasNoLines(): void
    {
        self::assertSame([], new CiLogExcerpt()->linesOf("\n  \n"));
    }
}
