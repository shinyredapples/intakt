<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Review\Infrastructure\CodexDiffParts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CodexDiffParts::class)]
final class CodexDiffPartsTest extends TestCase
{
    public function testEveryPartFromTheFirstToTheLastPutsTheWholeTextTogetherInOrder(): void
    {
        $parts = new CodexDiffParts([$this->part(2, 3, 'b'), $this->part(1, 3, 'a'), $this->part(3, 3, 'c')]);

        self::assertSame('abc', $parts->wholeText());
    }

    public function testAPartReadTwiceWithTheSameTextStillCounts(): void
    {
        $parts = new CodexDiffParts([$this->part(1, 2, 'a'), $this->part(1, 2, 'a'), $this->part(2, 2, 'b')]);

        self::assertSame('ab', $parts->wholeText());
    }

    public function testTheReadersRealPartsPutTogetherAreTheWholeFile(): void
    {
        $file = sys_get_temp_dir().'/intakt-diff-parts-'.bin2hex(random_bytes(6));
        $text = str_repeat("+// a changed line with an \u{e9}\n", 1_000).str_repeat('é', 9_000);
        file_put_contents($file, $text);

        try {
            $events = DiffReaderSession::on($file)->codexEventsReadingEveryPart();
        } finally {
            unlink($file);
        }

        self::assertGreaterThan(2, count($events));
        self::assertSame($text, new CodexDiffParts($events)->wholeText());
    }

    // JSON members have no order, so Codex may log a block's text before its type.
    public function testABlockWithItsTextBeforeItsTypeStillCounts(): void
    {
        $content = [['text' => 'Part 1 of 1.', 'type' => 'text'], ['text' => 'a', 'type' => 'text']];

        self::assertSame('a', new CodexDiffParts([$this->answer(1, $content)])->wholeText());
    }

    // The reader is JavaScript and cannot read the PHP constant, so this keeps the two part sizes from drifting apart.
    public function testThePartSizeIsTheOneTheReaderCutsTo(): void
    {
        $reader = (string) file_get_contents(dirname(__DIR__, 4).'/docker/job/read-review-diff.mjs');

        preg_match('/^const PART_BYTES = (\d+);$/m', $reader, $size);

        self::assertSame((string) CodexDiffParts::PART_BYTES, $size[1] ?? null);
    }

    public function testNoPartReadLeavesTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([['type' => 'turn.completed']])->wholeText());
    }

    public function testAMissingLastPartLeavesTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 2, 'a')])->wholeText());
    }

    public function testAMissingMiddlePartLeavesTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 3, 'a'), $this->part(3, 3, 'c')])->wholeText());
    }

    public function testAPartAnsweredWithTwoTextsLeavesTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 2, 'a'), $this->part(1, 2, 'x'), $this->part(2, 2, 'b')])->wholeText());
    }

    public function testPartsThatNameDifferentCountsLeaveTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 2, 'a'), $this->part(2, 2, 'b'), $this->part(3, 3, 'c')])->wholeText());
    }

    public function testAPartOfExactlyThePartSizeCounts(): void
    {
        $part = str_repeat('a', CodexDiffParts::PART_BYTES);

        self::assertSame($part, new CodexDiffParts([$this->part(1, 1, $part)])->wholeText());
    }

    // Larger than the reader gives, so Codex may have handed the model only a part of it.
    public function testAPartOverThePartSizeLeavesTheDiffUnread(): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 1, str_repeat('a', CodexDiffParts::PART_BYTES + 1))])->wholeText());
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $change
     */
    #[DataProvider('notTheReadersAnswer')]
    public function testACallThatIsNotACompletedAnswerOfTheReaderLeavesThatPartUnread(Closure $change): void
    {
        self::assertNull(new CodexDiffParts([$this->part(1, 2, 'a'), $change($this->part(2, 2, 'b'))])->wholeText());
    }

    /**
     * @return iterable<string, array{Closure(array<string, mixed>): array<string, mixed>}>
     */
    public static function notTheReadersAnswer(): iterable
    {
        $item = static fn (array $values): Closure => static fn (array $event): array => ['type' => $event['type'], 'item' => [...(is_array($event['item'] ?? null) ? $event['item'] : []), ...$values]];

        yield 'another server' => [$item(['server' => 'files'])];
        yield 'another tool' => [$item(['tool' => 'read_file'])];
        yield 'a failed call' => [$item(['status' => 'failed'])];
        yield 'a call still running' => [$item(['status' => 'in_progress'])];
        yield 'an error beside the result' => [$item(['error' => ['message' => 'timed out']])];
        yield 'no result' => [$item(['result' => null])];
        yield 'no label' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'b']], 'structured_content' => null]])];
        yield 'a third block' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'Part 2 of 2.'], ['type' => 'text', 'text' => 'b'], ['type' => 'text', 'text' => 'c']], 'structured_content' => null]])];
        yield 'a label of another form' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'part 2 of 2'], ['type' => 'text', 'text' => 'b']], 'structured_content' => null]])];
        yield 'a part beyond its count' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'Part 3 of 2.'], ['type' => 'text', 'text' => 'b']], 'structured_content' => null]])];
        yield 'an image block' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'Part 2 of 2.'], ['type' => 'image', 'text' => 'b']], 'structured_content' => null]])];
        yield 'a block with more fields' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'Part 2 of 2.'], ['type' => 'text', 'text' => 'b', 'annotations' => []]], 'structured_content' => null]])];
        yield 'an empty part' => [$item(['result' => ['content' => [['type' => 'text', 'text' => 'Part 2 of 2.'], ['type' => 'text', 'text' => '']], 'structured_content' => null]])];
        yield 'a started item' => [static fn (array $event): array => ['type' => 'item.started', 'item' => $event['item']]];
    }

    /**
     * @return array<string, mixed>
     */
    private function part(int $part, int $count, string $text): array
    {
        return $this->answer($part, [['type' => 'text', 'text' => sprintf('Part %d of %d.', $part, $count)], ['type' => 'text', 'text' => $text]]);
    }

    /**
     * @param list<array<string, string>> $content
     *
     * @return array<string, mixed>
     */
    private function answer(int $part, array $content): array
    {
        return ['type' => 'item.completed', 'item' => [
            'id' => 'item_'.$part,
            'type' => 'mcp_tool_call',
            'server' => CodexDiffParts::SERVER,
            'tool' => CodexDiffParts::TOOL,
            'arguments' => ['part' => $part],
            'result' => ['content' => $content, 'structured_content' => null],
            'error' => null,
            'status' => 'completed',
        ]];
    }
}
