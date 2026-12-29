<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\EnclosingLines;
use Intakt\Core\Lanes\Domain\MarkdownCodeSpan;
use Intakt\Core\Lanes\Domain\MarkdownScope;
use Intakt\Core\Lanes\Domain\MarkdownVerbatim;
use Intakt\Core\Lanes\Domain\MatchingWork;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(EnclosingLines::class)]
#[CoversClass(MarkdownScope::class)]
#[CoversClass(MarkdownCodeSpan::class)]
#[CoversClass(MarkdownVerbatim::class)]
#[CoversClass(MatchingWork::class)]
final class EnclosingLinesTest extends TestCase
{
    /**
     * @param list<string> $enclosing
     */
    #[DataProvider('pages')]
    public function testTheMovedLastLineOfAPageIsEnclosedByExactlyTheseLines(string $page, array $enclosing): void
    {
        $lines = explode("\n", $page);

        self::assertSame($enclosing, $this->enclosing($lines, [count($lines) - 1 => true]));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function pages(): iterable
    {
        yield 'nothing above' => ["text\n\nmoved", []];
        yield 'the heading path without closed sections' => ["# A\n## B\n### C\n## D\n\nmoved", ['# A', '## D']];
        yield 'an underlined heading of two lines' => ["Long\ntitle\n===\nSub\n---\nmoved", ['Long', 'title', 'Sub']];
        yield 'a "#" without a space is no heading' => ["# A\n#tag\n\nmoved", ['# A']];
        yield 'the parent item at each level, not a sibling' => ["- a\n- b\n  1. c\n  2. d\n     - moved", ['- b', '  2. d']];
        yield 'a second paragraph of an item' => ["- a\n\n  moved", ['- a']];
        yield 'an unindented line that goes on with the item\'s paragraph' => ["- a\nmoved", ['- a']];
        yield 'text after a list' => ["- a\n\nmoved", []];
        yield 'an item indented by a tab' => ["-\ta\n\t- b\n\n\t  moved", ["-\ta", "\t- b"]];
        yield 'a year does not start a list' => ["text\n2019. more\n   moved", []];
        yield 'a dash without a space is no item' => ["-a\n  moved", []];
        yield 'a rule is no item' => ["* * *\n  moved", []];
        yield 'the opening line of a quote and the heading in it' => ["# A\n> first\n> ## B\n> moved", ['# A', '> first', '> ## B']];
        yield 'a heading in a quote encloses nothing after it' => ["## A\n> # B\n\nmoved", ['## A']];
        yield 'a line that goes on with a quote without its marker' => ["> first\nmoved", ['> first']];
        yield 'a year right under a quote goes on with it' => ["> long\n2026. moved", ['> long']];
        yield 'a line under a year that goes on with a quote or opens an item' => ["> long\n2026) more\nmoved", ['> long', '2026) more']];
        yield 'an indented line right under a number under a quote' => ["> q\n2. a long item\n   moved", ['> q', '2. a long item']];
        yield 'an indented line a blank line below a number under a quote' => ["> q\n2. a long item\n\n   moved", ['2. a long item']];
        yield 'an indented line under a later number under a quote' => ["> q\n2. a\n3. b\n   moved", ['> q', '3. b']];
        yield 'a year under a quote that ended' => ["> long\n\n2026. moved", []];
        yield 'a year under a quote that ends with a heading' => ["> long\n> # A\n2026. moved", []];
        yield 'a year right under a quote in a quote' => ["> > long\n> 2026. moved", ['> > long']];
        yield 'a year right under a quote in a bullet item' => ["- > long\n2026. moved", ['- > long']];
        yield 'a number right under a list in a quote' => ["> 1. a\n2. moved", ['> 1. a']];
        yield 'an item that starts at 1 right under a quote' => ["> long\n1. More\n   moved", ['1. More']];
        yield 'a bullet item right under a quote' => ["> long\n- More\n  moved", ['- More']];
        yield 'a sibling of a numbered item' => ["1. a\n2. b\n   moved", ['2. b']];
        yield 'a sibling of a numbered item in a quote' => ["> 1. a\n> 2. b\n>    moved", ['> 1. a', '> 2. b']];
        yield 'a sibling of a numbered item that holds a quote' => ["1. > a\n2. b\n   moved", ['2. b']];
        yield 'a number of another list under an item that holds a quote' => ["1) > a\n2. moved", ['1) > a']];
        yield 'a list in a quote in a list' => ["- a\n  > - b\n  >   moved", ['- a', '  > - b']];
        yield 'the header row of a table' => ["| h | i |\n|---|:-:|\n| 1 | 2 |\n| moved | 3 |", ['| h | i |']];
        yield 'a table without outer pipes' => ["h | i\n- | -\nmoved | 3", ['h | i']];
        yield 'text after a table' => ["| h |\n|---|\n| 1 |\n\nmoved", []];
        yield 'the opening line of a fence, whose lines are no Markdown' => ["# A\n```sh\n# comment\n- x\n``\nmoved", ['# A', '```sh']];
        yield 'text after a fence' => ["~~~\n```\n~~~~\nmoved", []];
        yield 'a fence that ends with its quote' => ["> ```\n> x\n\nmoved", []];
        yield 'a heading in a comment' => ["# A\n<!-- note\n# no heading\n-->\nmoved", ['# A']];
        yield 'a heading in <pre>' => ["# A\n<pre>\n# no heading\n</pre>\nmoved", ['# A']];
        yield 'a heading in <div>, up to the blank line' => ["# A\n<div>\n# no heading\n</div>\n# none either\n\nmoved", ['# A']];
        yield 'a heading after the blank line in <details>' => ["# A\n<details><summary>s</summary>\n\n## B\n\nmoved", ['# A', '## B']];
        yield 'a <div> right under a paragraph' => ["# A\ntext\n<DIV class=\"x\">\n# no heading\n\nmoved", ['# A']];
        yield 'a <div> that ends with its item' => ["- <div>\n  # no heading\n\n# A\nmoved", ['# A']];
        yield 'a lone tag of another name' => ["# A\n\n<my-tag a=1 b='2' c>\n# no heading\n\nmoved", ['# A']];
        yield 'a lone closing tag' => ["# A\n\n</span>\n# no heading\n\nmoved", ['# A']];
        yield 'a lone tag that goes on with a paragraph' => ["# A\ntext\n<b>\n## B\nmoved", ['# A', '## B']];
        yield 'a lone tag that goes on with a quote without its marker' => ["> first\n<b>\nmoved", ['> first']];
        yield 'a tag with text after it' => ["# A\n\n<b>text</b>\n## B\nmoved", ['# A', '## B']];
        yield 'a processing instruction, a declaration and CDATA' => ["# A\n<?php\n# none\n?>\n<!DOCTYPE\n# none\n>\n<![CDATA[\n# none >\n]]>\nmoved", ['# A']];
        yield 'indented code' => ["# A\n\n    # code\n\nmoved", ['# A']];
        yield 'a page with Windows line ends' => ["# A\r\n\r\n- b\r\n  moved\r", ["# A\r", "- b\r"]];
    }

    /**
     * @param list<int> $without
     */
    #[TestWith(["[a](b)\n\n# [a](b)\n| [a](b) |\n|---|\n| [a](b) |", []])]
    #[TestWith(["```[a](b)\n[a](b)\n```\n[a](b)", [0, 1, 2]])]
    #[TestWith(["<!-- [a](b) -->\n[a](b)", [0]])]
    #[TestWith(["<!--\n[a](b)\n--> [a](b)\n[a](b)", [0, 1, 2]])]
    #[TestWith(["    [a](b)\n[a](b)\n    [a](b)", [0]])]
    #[TestWith(["- [a](b)\n\n      [a](b)\n\n  [a](b)", [2]])]
    #[TestWith(["`` [a](b)\n[a](b) `\n[a](b) ``\n[a](b)", [0, 1, 2]])]
    #[TestWith(["\\` [a](b)\n[a](b)", []])]
    #[TestWith(["\\`` [a](b)\n[a](b)\\` [a](b)\n[a](b)", [0, 1]])]
    #[TestWith(["` [a](b)\n\n[a](b)", [0]])]
    #[TestWith(["> q\n10. item\n\n    [a](b)", [3]])]
    #[TestWith(["> q\n2. ~~~\n   [a](b)", [1, 2]])]
    public function testLinesOfCodeOrRawHtmlHoldNoLink(string $page, array $without): void
    {
        $lines = explode("\n", $page);

        self::assertSame($without, array_values(array_filter(EnclosingLines::linesWithoutLinks($lines, new MatchingWork()), static fn (int $at): bool => '' !== $lines[$at])));
    }

    public function testAMovedHeadingEnclosesTheMovedTextUnderItAndEachLineIsNamedOnce(): void
    {
        self::assertSame(['# A', '## B'], $this->enclosing(['# A', '## B', 'one', 'two', '## C'], [1 => true, 2 => true, 3 => true, 4 => true]));
    }

    // Without the cap on the levels this line alone needs a million scopes and a trillion copied characters, so the test would not end.
    public function testALineOfAMillionQuoteMarkersOpensOnlyAsManyLevelsAsTheCapAllows(): void
    {
        self::assertSame([], $this->enclosing([str_repeat('>', 1_000_000)], [0 => true]));
    }

    // Two steps a line and one for each named line, because a heading of 50,000 lines named again for each moved line costs 2.5 billion.
    public function testAnUnderlinedHeadingOfManyLinesIsNamedOnceAndNotForEachMovedLineUnderIt(): void
    {
        $page = [...array_fill(0, 50_000, 'a'), '===', ...array_fill(0, 50_000, 'moved')];
        $work = new MatchingWork();

        $lines = EnclosingLines::of($page, array_fill_keys(range(50_001, 100_000), true), $work);

        self::assertSame([range(0, 49_999), true], [$lines, $work->allows(10_000_000 - 200_000)]);
    }

    // Without the look-behind this line alone needs half a trillion tries, so the test would not end.
    public function testALongRunOfBackslashesIsTriedOnce(): void
    {
        self::assertSame([], EnclosingLines::linesWithoutLinks([str_repeat('\\', 1_000_000).'x `a`'], new MatchingWork()));
    }

    /**
     * @param list<string>     $page
     * @param array<int, true> $moved
     *
     * @return list<string>
     */
    private function enclosing(array $page, array $moved): array
    {
        $lines = EnclosingLines::of($page, $moved, new MatchingWork());
        sort($lines);

        return array_map(static fn (int $at): string => $page[$at], $lines);
    }
}
