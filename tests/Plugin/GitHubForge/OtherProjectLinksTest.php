<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Gates\OtherProjectReferences;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\BacktickRuns;
use Intakt\Plugin\GitHubForge\Domain\HtmlBlock;
use Intakt\Plugin\GitHubForge\Domain\InlineMarkdown;
use Intakt\Plugin\GitHubForge\Domain\InlinePart;
use Intakt\Plugin\GitHubForge\Domain\ItemColumns;
use Intakt\Plugin\GitHubForge\Domain\MarkdownBlock;
use Intakt\Plugin\GitHubForge\Domain\MarkdownPlace;
use Intakt\Plugin\GitHubForge\Domain\OtherProjectLinks;
use Intakt\Plugin\GitHubForge\Domain\TableRow;
use Intakt\Plugin\GitHubForge\Domain\TextNotRead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OtherProjectLinks::class)]
#[CoversClass(MarkdownBlock::class)]
#[CoversClass(MarkdownPlace::class)]
#[CoversClass(HtmlBlock::class)]
#[CoversClass(ItemColumns::class)]
#[CoversClass(TableRow::class)]
#[CoversClass(InlineMarkdown::class)]
#[CoversClass(InlinePart::class)]
#[CoversClass(BacktickRuns::class)]
#[CoversClass(TextNotRead::class)]
final class OtherProjectLinksTest extends TestCase
{
    #[DataProvider('plainReferences')]
    public function testAReferenceToAnotherProjectIsPutInCode(string $text, string $repaired): void
    {
        self::assertSame($repaired, $this->unlinked($text));
    }

    #[DataProvider('plainReferences')]
    public function testTheGateFindsNoReferenceInARepairedText(string $text, string $repaired): void
    {
        self::assertNotSame([], new OtherProjectReferences()->in($text));
        self::assertSame([], new OtherProjectReferences()->in($repaired));
    }

    #[DataProvider('plainReferences')]
    public function testARepairedTextIsNotChangedAgain(string $text, string $repaired): void
    {
        self::assertSame($repaired, $this->unlinked($repaired));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function plainReferences(): iterable
    {
        yield 'issue shorthand' => ['See symfony/symfony#68358.', 'See `symfony/symfony#68358`.'];
        yield 'commit shorthand' => ['See symfony/symfony@0a1b2c3d.', 'See `symfony/symfony@0a1b2c3d`.'];
        yield 'issue address' => ['See https://github.com/symfony/symfony/issues/68358.', 'See `https://github.com/symfony/symfony/issues/68358`.'];
        yield 'pull request address with a path' => ['https://github.com/symfony/ai/pull/12/files#diff-1', '`https://github.com/symfony/ai/pull/12/files#diff-1`'];
        yield 'commit address' => ['https://github.com/symfony/ai/commit/0a1b2c3d4e5f', '`https://github.com/symfony/ai/commit/0a1b2c3d4e5f`'];
        yield 'addresses without a scheme' => ['github.com/symfony/ai/pull/12 www.github.com/symfony/ai/pull/12', '`github.com/symfony/ai/pull/12` `www.github.com/symfony/ai/pull/12`'];
        yield 'address in parentheses' => ['Fixed (see https://github.com/symfony/ai/pull/12).', 'Fixed (see `https://github.com/symfony/ai/pull/12`).'];
        yield 'address in bold' => ['**https://github.com/symfony/ai/pull/12**', '**`https://github.com/symfony/ai/pull/12`**'];
        yield 'shorthand in underscore emphasis' => ['_symfony/ai#12_', '_`symfony/ai#12`_'];
        yield 'autolink' => ['See <https://github.com/symfony/ai/pull/12>', 'See `https://github.com/symfony/ai/pull/12`'];
        yield 'two autolinks in a row' => ['<https://github.com/symfony/ai/pull/1><https://github.com/symfony/ai/pull/2>', '`https://github.com/symfony/ai/pull/1` `https://github.com/symfony/ai/pull/2`'];
        yield 'link' => ['See [the report](https://github.com/symfony/ai/pull/12 "Fix") here.', 'See [the report] (`https://github.com/symfony/ai/pull/12` "Fix") here.'];
        yield 'link whose text is a reference' => ['[symfony/ai#12](https://github.com/symfony/ai/pull/12)', '[`symfony/ai#12`] (`https://github.com/symfony/ai/pull/12`)'];
        yield 'link after another link' => ['[a](https://example.com/)[b](https://github.com/symfony/ai/pull/12)', '[a](https://example.com/)[b] (`https://github.com/symfony/ai/pull/12`)'];
        yield 'link definition' => ["See [it].\n\n[it]: https://github.com/symfony/ai/pull/12", "See [it].\n\n\\[it]: `https://github.com/symfony/ai/pull/12`"];
        yield 'HTML link' => ['<a href="https://github.com/symfony/ai/pull/12">it</a>', '`<a href="https://github.com/symfony/ai/pull/12">`it</a>'];
        yield 'two references on one line' => ['symfony/ai#1 and symfony/ai#2', '`symfony/ai#1` and `symfony/ai#2`'];
        yield 'after a code span' => ['`a`symfony/ai#12', '`a` `symfony/ai#12`'];
        yield 'before a code span' => ['symfony/ai#12`a`', '`symfony/ai#12` `a`'];
        yield 'after an unpaired backtick' => ['See ` and symfony/ai#12', 'See ` and ``symfony/ai#12``'];
        yield 'right after an unpaired backtick' => ['See `symfony/ai#12', 'See ` ``symfony/ai#12``'];
        yield 'after an escaped backtick' => ['See \\`symfony/ai#12`', 'See \\` `symfony/ai#12` `'];
        yield 'on the next line' => ["Line\nsymfony/ai#12\r\nLine", "Line\n`symfony/ai#12`\r\nLine"];
        yield 'after a closed fence' => ["```\nlog\n```\nsymfony/ai#12", "```\nlog\n```\n`symfony/ai#12`"];
        yield 'after a fence its list item left open' => ["- Example:\n  ```\n  code\n\nOutside: symfony/ai#12", "- Example:\n  ```\n  code\n\nOutside: `symfony/ai#12`"];
        yield 'after a fence its quote left open' => ["> ```\n> code\n\nsymfony/ai#12", "> ```\n> code\n\n`symfony/ai#12`"];
        yield 'in the next list item after an unpaired backtick' => ["- see `this\n- symfony/ai#12 and `that", "- see `this\n- `symfony/ai#12` and `that"];
        yield 'after a heading with an unpaired backtick' => ["## see `this\nsymfony/ai#12 and `that", "## see `this\n`symfony/ai#12` and `that"];
        yield 'after a setext heading with an unpaired backtick' => ["On `foo\n===\nsymfony/ai#12 and `that", "On `foo\n===\n`symfony/ai#12` and `that"];
        yield 'in a table cell' => ["| a | `b |\n|---|---|\n| symfony/ai#12 | `c |", "| a | `b |\n|---|---|\n| `symfony/ai#12` | `c |"];
        yield 'in an indented code block' => ["Text\n\n    symfony/ai#12", "Text\n\n    `symfony/ai#12`"];
        yield 'in an HTML block' => ["<details>\n`symfony/ai#12` https://github.com/symfony/ai/pull/12\n</details>", "<details>\n`<code>symfony&#47;ai#12</code>` <code>https:&#47;&#47;github.com&#47;symfony&#47;ai&#47;pull&#47;12</code>\n</details>"];
        yield 'HTML link in an HTML block' => ["<div>\n<a href=\"https://github.com/symfony/ai/pull/12\">it</a>\n</div>", "<div>\n<code>&lt;a href=\"https:&#47;&#47;github.com&#47;symfony&#47;ai&#47;pull&#47;12\"&gt;</code>it</a>\n</div>"];
        yield 'after a comment block' => ["<!--\n~~~\n-->\nsymfony/ai#12", "<!--\n~~~\n-->\n`symfony/ai#12`"];
        yield 'after a comment without an end' => ["See <!--\n\nsymfony/ai#12 -->", "See <!--\n\n`symfony/ai#12` -->"];
        yield 'an opt-in without a reason' => ['symfony/ai#12 <!-- upstream-link: -->', '`symfony/ai#12` <!-- upstream-link: -->'];
        yield 'an opt-in on another line' => ["symfony/ai#1 <!-- upstream-link: reply -->\nsymfony/ai#2", "symfony/ai#1 <!-- upstream-link: reply -->\n`symfony/ai#2`"];
        yield 'an opt-in after a line break at the start' => ["\nsymfony/ai#1 <!-- upstream-link: reply -->\nsymfony/ai#2", "\nsymfony/ai#1 <!-- upstream-link: reply -->\n`symfony/ai#2`"];
        yield 'an opt-in in backticks' => ['symfony/ai#12 `<!-- upstream-link: wanted -->`', '`symfony/ai#12` `<!-- upstream-link: wanted -->`'];
    }

    #[DataProvider('textsThatStay')]
    public function testATextWithoutAPlainReferenceToAnotherProjectStaysAsItIs(string $text): void
    {
        self::assertSame($text, $this->unlinked($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsThatStay(): iterable
    {
        yield 'nothing' => [''];
        yield 'this repository' => ['shinyredapples/intakt#1 ShinyRedApples/Intakt@0a1b2c3d https://github.com/ShinyRedApples/intakt/pull/4583'];
        yield 'a number alone' => ['Fixes #4583'];
        yield 'a code span' => ['`symfony/ai#12` and `` `https://github.com/symfony/ai/pull/12` ``'];
        yield 'a code span across a line break' => ["See `\nsymfony/ai#12` here"];
        yield 'a code span across a line without its quote marker' => ["> See `a\nsymfony/ai#12 b`"];
        yield 'a code span across a line outside its list item' => ["- See `a\nsymfony/ai#12 b`"];
        yield 'a code span across a number that starts no list' => ["See `a\n2. symfony/ai#12 b`"];
        yield 'a code span after a tag at the start of a line' => ['<b>x</b> `symfony/ai#12`'];
        yield 'a code span holding a tag opener' => ['`<span title="` and `symfony/ai#12`'];
        yield 'a fence' => ["```\nsymfony/ai#12\n\nsymfony/ai#13\n```"];
        yield 'a fence without an end' => ["~~~~\nsymfony/ai#12\n~~~\nsymfony/ai#13"];
        yield 'a fence in a list item' => ["- Example:\n\n  ```\n  symfony/ai#12\n  ```"];
        yield 'a fence on the line of its list marker' => ["1. - ```\n     symfony/ai#12\n     ```"];
        yield 'a fence in a quote' => ["> ```\n> > symfony/ai#12\n> ```"];
        yield 'a comment' => ['<!-- symfony/ai#12 -->'];
        yield 'a comment block across a blank line' => ["<!--\n\nsymfony/ai#12\n-->"];
        yield 'an opt-in before its reference' => ['<!-- upstream-link: reply for its maintainers --> See https://github.com/symfony/ai/pull/12'];
        yield 'an opt-in after its reference' => ['See [it](https://github.com/symfony/ai/pull/12) <!-- upstream-link: reply for its maintainers -->'];
        yield 'an address of another host' => ['https://example.com/symfony/ai/pull/12?next=other/repo#34'];
        yield 'a query value after a closing parenthesis' => ['https://localhost/?q=)&token=private/repo@deadbeef'];
        yield 'another page of a repository' => ['https://github.com/symfony/ai/blob/main/README.md#L12 and https://github.com/symfony/ai'];
        yield 'a path' => ['Read docs/user/README.md#setup and src/Core/Git@v1'];
    }

    public function testTheRepositoryWrittenToDecidesWhichReferenceIsAnotherProjects(): void
    {
        self::assertSame('acme/widget#1 `shinyredapples/intakt#2`', new OtherProjectLinks('acme/widget')->unlinked('acme/widget#1 shinyredapples/intakt#2'));
    }

    public function testALongTextOfUnpairedBackticksIsRepaired(): void
    {
        $text = implode(' ', array_map(static fn (int $length): string => str_repeat('`', $length), range(1, 300)));

        self::assertSame($text.' '.str_repeat('`', 301).'symfony/ai#12'.str_repeat('`', 301), $this->unlinked($text.' symfony/ai#12'));
    }

    public function testATextThatCannotBeReadIsRefusedAndNotReturnedAsItIs(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $this->expectExceptionObject(new ForgeWriteFailed('The text could not be read for references to other projects, so it is not posted: Backtrack limit exhausted.'));

            $this->unlinked('See '.str_repeat('a', 2000).' symfony/ai#12');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
            ini_set('pcre.jit', (string) $jit);
        }
    }

    private function unlinked(string $text): string
    {
        return new OtherProjectLinks('shinyredapples/intakt')->unlinked($text);
    }
}
