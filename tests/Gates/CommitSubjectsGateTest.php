<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CommitSubjectsGate;
use Intakt\Gates\FencedCodeBlocks;
use Intakt\Gates\MarkdownCodeBlocks;
use Intakt\Gates\MarkdownFencePosition;
use Intakt\Gates\MarkdownHtmlBlock;
use Intakt\Gates\MarkdownHtmlKind;
use Intakt\Gates\MarkdownLineKinds;
use Intakt\Gates\MarkdownListIndents;
use Intakt\Gates\MarkdownPage;
use Intakt\Gates\MarkdownProse;
use Intakt\Gates\MarkdownQuotes;
use Intakt\Gates\MarkdownTextLines;
use Intakt\Gates\MarkdownVisibleText;
use Intakt\Gates\OtherProjectReferences;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(CommitSubjectsGate::class)]
#[CoversClass(OtherProjectReferences::class)]
#[CoversClass(MarkdownProse::class)]
#[CoversClass(MarkdownVisibleText::class)]
#[CoversClass(MarkdownHtmlBlock::class)]
#[UsesClass(MarkdownHtmlKind::class)]
#[UsesClass(Workspace::class)]
#[UsesClass(MarkdownCodeBlocks::class)]
#[UsesClass(FencedCodeBlocks::class)]
#[UsesClass(MarkdownListIndents::class)]
#[UsesClass(MarkdownTextLines::class)]
#[UsesClass(MarkdownFencePosition::class)]
#[UsesClass(MarkdownLineKinds::class)]
#[UsesClass(MarkdownPage::class)]
#[UsesClass(MarkdownQuotes::class)]
final class CommitSubjectsGateTest extends SandboxTestCase
{
    public function testConventionalSubjectsPass(): void
    {
        $run = $this->checkCommitsWith(['feat(order): place an order', 'fix: round half up', 'refactor(core)!: rename the bus', 'revert: undo the rename']);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testASubjectWithoutAConventionalTypeFails(): void
    {
        $run = $this->checkCommitsWith(['feat: fine', 'wip more things']);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertSame(1, substr_count($run->findingsOf('commits'), 'subject: not in the form type(scope): subject'), $run->output());
    }

    public function testASubjectFindingDoesNotRepeatTheSubjectText(): void
    {
        $run = $this->checkCommitsWith(['update https://github.com/example-owner/example-repo/issues/12?token=synthetic-value']);

        self::assertStringContainsString('subject: not in the form type(scope): subject', $run->findingsOf('commits'));
        self::assertStringContainsString('subject: github.com/example-owner/example-repo/issues/12 links another project', $run->findingsOf('commits'));
        self::assertStringNotContainsString('synthetic-value', $run->output());
    }

    public function testATooLongSubjectIsReportedWithItsLength(): void
    {
        $run = $this->checkCommitsWith(['feat: '.str_repeat('a', 95)]);

        self::assertStringContainsString('subject: longer than 100 characters (101)', $run->findingsOf('commits'));
    }

    public function testAReferenceInTheQueryOfAnotherProjectsAddressIsNotReportedAgain(): void
    {
        self::assertSame(
            [[1, 'github.com/example-owner/example-repo/issues/12']],
            new OtherProjectReferences()->in('fix: see https://github.com/example-owner/example-repo/issues/12?next=other/repo#34'),
        );
    }

    public function testBalancedParenthesesInTheQueryOfAnotherProjectsAddressAreNotReported(): void
    {
        self::assertSame(
            [[1, 'github.com/symfony/ai/pull/12']],
            new OtherProjectReferences()->in('fix: see https://github.com/symfony/ai/pull/12?token=(private/repo@deadbeef)'),
        );
    }

    public function testAReferenceAfterAnAddressIsStillFound(): void
    {
        self::assertSame(
            [[1, 'github.com/symfony/ai/pull/1'], [1, 'other/repo#2']],
            new OtherProjectReferences()->in('fix: see https://github.com/symfony/ai/pull/1?x=y and other/repo#2'),
        );
    }

    public function testAnUnknownTypeFails(): void
    {
        self::assertTrue($this->checkCommitsWith(['feature: add a thing'])->failed('commits'));
    }

    public function testAMissingSpaceAfterTheColonFails(): void
    {
        self::assertTrue($this->checkCommitsWith(['feat:add a thing'])->failed('commits'));
    }

    public function testASubjectOfOneHundredCharactersPasses(): void
    {
        $subject = 'feat: '.str_repeat('a', 94);

        self::assertTrue($this->checkCommitsWith([$subject])->passed('commits'));
    }

    public function testASubjectOfMoreThanOneHundredCharactersFails(): void
    {
        $subject = 'feat: '.str_repeat('a', 95);

        self::assertTrue($this->checkCommitsWith([$subject])->failed('commits'));
    }

    public function testAReferenceBetweenBackticksInSeparateCellsOfATableWithWindowsLineEndingsFails(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $message = implode("\r\n", ['fix: notes', '', '| A | B | C |', '|---|---|---|', '| `foo | symfony/ai#12 | bar` |', '']);
        $sandbox->git('commit', '--quiet', '--allow-empty', '--cleanup=verbatim', '-m', $message);

        $run = $sandbox->runGate(new CommitSubjectsGate());

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('message line 5: symfony/ai#12 links another project', $run->findingsOf('commits'));
    }

    public function testALongBodyDoesNotCountTowardsTheSubjectLength(): void
    {
        $run = $this->checkCommitsWith(["feat: add a thing\n\n".str_repeat('word ', 40)]);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testASubjectGitWouldShowLongerThanOneHundredCharactersFails(): void
    {
        $run = $this->checkCommitsWith(['fix: '.str_repeat('x', 92)."\n    y"]);

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAPlainReferenceToAnotherProjectInTheSubjectFails(): void
    {
        $run = $this->checkCommitsWith(['fix: follow symfony/symfony#68358']);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('subject: symfony/symfony#68358 links another project', $run->findingsOf('commits'));
    }

    public function testAPlainReferenceToAnotherProjectInTheBodyFailsWithItsLine(): void
    {
        $run = $this->checkCommitsWith(["fix: round half up\n\nSee the report in\nsymfony/symfony#68358 for details.", 'docs: clean follow-up']);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('message line 4: symfony/symfony#68358 links another project', $run->findingsOf('commits'));
        self::assertStringNotContainsString('docs: clean follow-up', $run->findingsOf('commits'));
    }

    public function testAFindingNamesOnlyTheRepositoryAndNumberOfAnAddress(): void
    {
        $run = $this->checkCommitsWith(["fix: update notes\n\nSee https://github.com/example-owner/example-repo/issues/12?token=synthetic-value#top"]);

        self::assertStringContainsString('message line 3: github.com/example-owner/example-repo/issues/12 links another project', $run->findingsOf('commits'));
        self::assertStringNotContainsString('synthetic-value', $run->output());
    }

    public function testAnUnlinkedReferenceToAnotherProjectPassesTheGate(): void
    {
        $run = $this->checkCommitsWith(["fix: follow `symfony/symfony#68358`\n\nSee `https://github.com/symfony/ai/pull/12` and shinyredapples/intakt#4583."]);

        self::assertTrue($run->passed('commits'), $run->output());
    }

    #[DataProvider('plainOtherProjectReferences')]
    public function testEachFormOfAPlainReferenceToAnotherProjectIsFound(string $reference, string $reported): void
    {
        self::assertSame([[1, $reported]], new OtherProjectReferences()->in('fix: follow '.$reference));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function plainOtherProjectReferences(): iterable
    {
        yield 'issue shorthand' => ['symfony/symfony#68358', 'symfony/symfony#68358'];
        yield 'commit shorthand' => ['symfony/symfony@0a1b2c3d', 'symfony/symfony@0a1b2c3d'];
        yield 'issue address' => ['https://github.com/symfony/symfony/issues/68358', 'github.com/symfony/symfony/issues/68358'];
        yield 'pull request address' => ['https://github.com/symfony/ai/pull/12', 'github.com/symfony/ai/pull/12'];
        yield 'commit address' => ['https://github.com/symfony/ai/commit/0a1b2c3d4e5f', 'github.com/symfony/ai/commit/0a1b2c3d4e5f'];
        yield 'address without scheme' => ['github.com/symfony/ai/pull/12', 'github.com/symfony/ai/pull/12'];
        yield 'address in angle brackets' => ['<https://github.com/symfony/ai/pull/12>', 'github.com/symfony/ai/pull/12'];
        yield 'address with a path after the number' => ['https://github.com/symfony/ai/pull/12/files#diff-1', 'github.com/symfony/ai/pull/12'];
        yield 'www address without scheme' => ['www.github.com/symfony/ai/pull/12', 'github.com/symfony/ai/pull/12'];
        yield 'www address with scheme' => ['https://www.github.com/symfony/ai/pull/12', 'github.com/symfony/ai/pull/12'];
        yield 'issue shorthand in underscore emphasis' => ['_symfony/ai#12_', 'symfony/ai#12'];
        yield 'commit shorthand in strong underscore emphasis' => ['__symfony/ai@0a1b2c3d__', 'symfony/ai@0a1b2c3d'];
        yield 'www address in underscore emphasis' => ['_www.github.com/symfony/ai/pull/12_', 'github.com/symfony/ai/pull/12'];
    }

    #[DataProvider('acceptedOtherProjectReferences')]
    public function testAnUnlinkedOrOptedInReferenceToAnotherProjectPasses(string $message): void
    {
        self::assertSame([], new OtherProjectReferences()->in($message));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function acceptedOtherProjectReferences(): iterable
    {
        yield 'shorthand in backticks in the subject' => ['fix: follow `symfony/symfony#68358`'];
        yield 'commit shorthand in backticks in the body' => ["fix: round half up\n\nLike `symfony/symfony@0a1b2c3d` did."];
        yield 'address in backticks' => ["fix: round half up\n\nSee `https://github.com/symfony/symfony/issues/68358`."];
        yield 'address in double backticks' => ["fix: round half up\n\nSee `` `https://github.com/symfony/ai/pull/12` ``."];
        yield 'address in a fenced block' => ["fix: round half up\n\n```\nhttps://github.com/symfony/ai/pull/12\n```"];
        yield 'opt-in on the same line' => ["fix: round half up\n\nReported as https://github.com/symfony/ai/pull/12 <!-- upstream-link: reply for its maintainers -->"];
        yield 'this repository in shorthand' => ['fix: follow shinyredapples/intakt#4583'];
        yield 'this repository in another letter case' => ['fix: follow ShinyRedApples/Intakt#4583'];
        yield 'this repository as an address' => ["fix: round half up\n\nSee https://github.com/shinyredapples/intakt/pull/4583."];
        yield 'a same-repository number' => ['fix: follow #4583'];
        yield 'a path that is no reference' => ['fix: read docs/user/README.md#setup'];
        yield 'backticks spanning a line break' => ["fix: round half up\n\nSee `\nsymfony/ai#12` for context."];
        yield 'a quoted fenced block' => ["fix: round half up\n\n> ```\n> symfony/ai#12\n> ```"];
        yield 'a fenced block in a list item' => ["fix: round half up\n\n- Example:\n  ```\n  symfony/ai#12\n  ```"];
        yield 'an HTML comment' => ["fix: round half up\n\nSee <!-- symfony/ai#12 -->"];
        yield 'a comment block across a blank line' => ["fix: round half up\n\n<!--\n\nsymfony/ai#12\n-->"];
        yield 'a comment block in a list item across a blank line' => ["fix: round half up\n\n- <!--\n\n  symfony/ai#12\n  -->"];
        yield 'a quote marker inside a fence' => ["fix: round half up\n\n~~~\n> symfony/ai#12\n~~~"];
        yield 'a reference in the query of another address' => ['fix: see https://example.com/?next=other/repo#34'];
        yield 'a reference in parentheses in the query of another address' => ['fix: see https://example.com/?token=(private/repo@deadbeef)'];
        yield 'a quote marker inside a comment block' => ["fix: round half up\n\n<!--\n> symfony/ai#12\n-->"];
        yield 'a deeper quote marker inside a quoted comment block' => ["fix: round half up\n\n> <!--\n> > symfony/ai#12\n> -->"];
        yield 'backticks after a less-than sign that opens no tag' => ["fix: round half up\n\nSee a <b `symfony/ai#12`"];
        yield 'in the query of an autolink holding backticks' => ['fix: see <https://localhost/?q=`abc`&token=private/repo@deadbeef>'];
        yield 'in the query of an autolink holding a backtick and a bracket' => ['fix: see <https://localhost/?q=`[`&t=private/repo@deadbeef>'];
        yield 'an HTML tag inside a code span' => ["fix: round half up\n\nSee `<span title=\"` and `symfony/ai#12`"];
        yield 'a code span after an autolink holding a backtick' => ['fix: <https://example.org/a`b> `owner/repo#12`'];
        yield 'a code span after an HTML tag holding a backtick' => ['fix: <span title="a`b"> `owner/repo#12` </span>'];
        yield 'a code span after a code span holding a pipe outside a table' => ['fix: `a|b` `owner/repo#12`'];
        yield 'a code span after a heading that ends a table' => ["fix: notes\n\n| A | B |\n|---|---|\n| 1 | 2 |\n## Notes\n`a|b owner/repo#12`"];
        yield 'a code span in a table inside a list item' => ["fix: round half up\n\n- | a | `owner/repo#12` |\n  |---|---|"];
        yield 'a code span after a processing instruction holding a backtick' => ['fix: <?a`b?> `owner/repo#12`'];
        yield 'a code span in a table cell with CRLF line endings' => ["fix: notes\r\n\r\n| A | B |\r\n|---|---|\r\n| `owner/repo#12` | b |\r\n"];
        yield 'a code span across pipes whose delimiter row has fewer cells' => ["fix: round half up\n\n| a | `b |\n|---|\n| symfony/ai#12 | `c |"];
    }

    #[DataProvider('stillLinkedOtherProjectReferences')]
    public function testAReferenceThatGithubStillLinksFails(string $message): void
    {
        self::assertSame(['symfony/ai#12'], array_column(new OtherProjectReferences()->in($message), 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function stillLinkedOtherProjectReferences(): iterable
    {
        yield 'between backticks in separate cells of a table with CRLF line endings' => ["fix: notes\r\n\r\n| A | B | C |\r\n|---|---|---|\r\n| `foo | symfony/ai#12 | bar` |\r\n"];
        yield 'between backticks in separate cells of a table with CR line endings' => ["fix: notes\r\r| A | B | C |\r|---|---|---|\r| `foo | symfony/ai#12 | bar` |\r"];
        yield 'after a heading with CRLF line endings that ends a backtick run' => ["fix: notes\r\n\r\n`a\r\n## Notes\r\nsymfony/ai#12 b`\r\n"];
        yield 'an opt-in without a reason' => ["fix: round half up\n\nSee symfony/ai#12 <!-- upstream-link: -->"];
        yield 'an opt-in on another line' => ["fix: round half up\n\nSee <!-- upstream-link: wanted -->\nand symfony/ai#12 too."];
        yield 'an opt-in inside backticks' => ["fix: round half up\n\nSee symfony/ai#12 `<!-- upstream-link: wanted -->`"];
        yield 'an escaped opt-in' => ["fix: round half up\n\nSee symfony/ai#12 \\<!-- upstream-link: wanted -->"];
        yield 'an escaped backtick' => ["fix: round half up\n\nSee \\`symfony/ai#12`"];
        yield 'an unmatched backtick' => ["fix: round half up\n\nSee `symfony/ai#12"];
        yield 'after a closed fenced block' => ["fix: round half up\n\n```\nlog\n```\nsymfony/ai#12"];
        yield 'after an inline run of three backticks' => ["fix: round half up\n\n```code``` here\nsymfony/ai#12"];
        yield 'after a fence whose info string holds a backtick' => ["fix: round half up\n\n```bad`info\nsymfony/ai#12"];
        yield 'after a fence its list item left open' => ["fix: round half up\n\n- Example:\n  ```\n  code\n\nOutside: symfony/ai#12"];
        yield 'after a fence its quote left open' => ["fix: round half up\n\n> ```\n> code\n\nsymfony/ai#12"];
        yield 'after a fence holding a quote marker' => ["fix: round half up\n\n~~~\n> example\n~~~\nsymfony/ai#12"];
        yield 'after a closed comment block' => ["fix: round half up\n\n<!--\nnote\n-->\nsymfony/ai#12"];
        yield 'after a comment block holding a fence marker' => ["fix: round half up\n\n<!--\n~~~\n-->\nsymfony/ai#12"];
        yield 'after an inline comment opening a blank line ends' => ["fix: round half up\n\nSee <!--\n\nsymfony/ai#12 -->"];
        yield 'in the next list item after an unmatched backtick' => ["fix: round half up\n\n- see `this\n- symfony/ai#12 and `that"];
        yield 'on the line after a heading with an unmatched backtick' => ["fix: round half up\n\n## see `this\nsymfony/ai#12 and `that"];
        yield 'after a comment block that follows an unmatched backtick' => ["fix: round half up\n\nSee `example\n<!-- note -->\nsymfony/ai#12 and `more"];
        yield 'before a comment block that precedes an unmatched backtick' => ["fix: round half up\n\nSee `example symfony/ai#12\n<!-- note -->\nand `more"];
        yield 'after a setext underline that follows an unmatched backtick' => ["fix: round half up\n\nNotes on `foo\n===\nSee symfony/ai#12 and `bar`"];
        yield 'in a table cell between cells with unmatched backticks' => ["fix: round half up\n\n| a | `b |\n|---|---|\n| symfony/ai#12 | `c |"];
        yield 'after an HTML block start that follows an unmatched backtick' => ["fix: round half up\n\nSee `example\n<div>\nsymfony/ai#12 and `more"];
        yield 'after an inline comment that closes at once' => ["fix: round half up\n\nSee <!--> symfony/ai#12 -->"];
        yield 'after an inline comment of three dashes that closes at once' => ["fix: round half up\n\nSee <!---> symfony/ai#12 -->"];
        yield 'after a comment block that closes at once' => ["fix: round half up\n\n<!-->\nSee symfony/ai#12\n-->"];
        yield 'in an indented code block' => ["fix: round half up\n\n    symfony/ai#12"];
        yield 'in backticks inside an HTML block' => ["fix: round half up\n\n<div>\n`symfony/ai#12`\n</div>"];
        yield 'after a list item holding an unfinished comment' => ["fix: round half up\n\n- <!-- note\n\nOutside symfony/ai#12\n\n-->"];
        yield 'after an HTML block holding a fence marker' => ["fix: round half up\n\n<div>\n~~~\n</div>\n\nSee symfony/ai#12"];
        yield 'in backticks inside an indented HTML block' => ["fix: round half up\n\n  <div>\n`symfony/ai#12`\n</div>"];
        yield 'after an indented HTML block holding a fence marker' => ["fix: round half up\n\n  <div>\n~~~\n</div>\n\nsymfony/ai#12"];
        yield 'in backticks inside an HTML block indented three spaces' => ["fix: round half up\n\n   <details>\n`symfony/ai#12`\n</details>"];
        yield 'between unmatched backticks on table rows without pipes' => ["fix: round half up\n\n| a | b |\n|---|---|\nSee `one\nSee symfony/ai#12 and `two"];
        yield 'after a comment block opened on a list continuation line' => ["fix: round half up\n\n- Notes\n  <!-- note\n\nOutside symfony/ai#12\n\n-->"];
        yield 'in a list item after a comment block opened on a continuation line' => ["fix: round half up\n\n- Notes\n  <!-- note\n\n- symfony/ai#12\n\n-->"];
        yield 'after an autolink holding a backtick before a code span' => ['fix: see <https://localhost/a`> symfony/ai#12 and `more`'];
        yield 'after a double-quoted HTML attribute holding a backtick' => ["fix: round half up\n\nSee <span title=\"`\"> symfony/ai#12`"];
        yield 'after an email autolink holding a backtick' => ["fix: round half up\n\nSee <a`b@example.com> symfony/ai#12 `c`"];
        yield 'after a single-quoted HTML attribute holding a backtick' => ["fix: round half up\n\nSee <i title='`'> symfony/ai#12 `x"];
        yield 'after a processing instruction holding a backtick' => ["fix: round half up\n\nSee <?a`b?> symfony/ai#12 `c`"];
        yield 'after a declaration holding a backtick' => ["fix: round half up\n\nSee <!DOCTYPE a`b> symfony/ai#12 `c`"];
        yield 'after a CDATA section holding a backtick' => ["fix: round half up\n\nSee <![CDATA[a`b]]> symfony/ai#12 `c`"];
        yield 'after a code span holding a pipe outside a table' => ['fix: `a|b` symfony/ai#12 and `more`'];
        yield 'after an autolink holding a pipe outside a table' => ['fix: <urn:a|b`c> symfony/ai#12 and `more`'];
        yield 'after an HTML attribute holding a pipe outside a table' => ['fix: <span title="a|b`c"></span> symfony/ai#12 and `more`'];
        yield 'in a table inside a list item' => ["fix: round half up\n\n- | a | `b |\n  |---|---|\n  | symfony/ai#12 | `c |"];
        yield 'in a table inside a numbered item' => ["fix: round half up\n\n10. | a | `b |\n    |---|---|\n    | symfony/ai#12 | `c |"];
        yield 'in a table inside an item with a parenthesis' => ["fix: round half up\n\n1234) | a | `b |\n      |---|---|\n      | symfony/ai#12 | `c |"];
        yield 'after a heading that ends a table' => ["fix: notes\n\n| A | B |\n|---|---|\n| 1 | 2 |\n## Notes\n`a|b` symfony/ai#12 and `more`"];
        yield 'after a heading and a blank line that end a table' => ["fix: notes\n\n| A | B |\n|---|---|\n| 1 | 2 |\n## Notes\n\n`a|b` symfony/ai#12 and `more`"];
        yield 'after an HTML comment line that ends a table' => ["fix: notes\n\n| A | B |\n|---|---|\n| 1 | 2 |\n<!-- note -->\n`a|b` symfony/ai#12 and `more`"];
        yield 'after a fence that ends a table' => ["fix: notes\n\n| A | B |\n|---|---|\n| 1 | 2 |\n```\ncode\n```\n`a|b` symfony/ai#12 and `more`"];
    }

    #[DataProvider('referencesSharingATokenWithAnAddress')]
    public function testAReferenceRightAfterAnAddressFailsWithoutItsText(string $message): void
    {
        self::assertSame([OtherProjectReferences::AFTER_AN_ADDRESS], array_column(new OtherProjectReferences()->in($message), 1));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function referencesSharingATokenWithAnAddress(): iterable
    {
        yield 'in a link right after another link' => ["fix: round half up\n\n[local](https://example.com/)[upstream](symfony/ai#12)"];
        yield 'an address in a link right after another link' => ["fix: round half up\n\n[local](https://example.com/)[upstream](https://github.com/symfony/ai/pull/12)"];
        yield 'in a table cell after an address' => ["fix: round half up\n\n|a|b|\n|---|---|\n|https://example.com/|symfony/ai#12|"];
        yield 'right after the closing parenthesis of a link' => ["fix: round half up\n\n[local](https://example.com/)symfony/ai#12"];
        yield 'after two closing parentheses in angle brackets' => ['fix: see <https://localhost/?q=))&token=private/repo@deadbeef>'];
        yield 'after two closing parentheses' => ['fix: see https://localhost/?q=))&token=private/repo@deadbeef'];
        yield 'after a closed and an opened parenthesis in angle brackets' => ['fix: see <https://localhost/?q=)(x)&token=private/repo@deadbeef>'];
        yield 'after a closing parenthesis and bracket' => ['fix: see https://localhost/?q=)]&token=private/repo@deadbeef'];
        yield 'after a closing bracket and an opening parenthesis' => ['fix: see https://localhost/?q=](private/repo@deadbeef'];
        yield 'after a closing parenthesis and a pipe' => ['fix: see https://localhost/?q=)|token=private/repo@deadbeef'];
        yield 'after two closing parentheses in a link destination' => ['fix: see [local](https://localhost/?q=))&token=private/repo@deadbeef)'];
        yield 'after two closing parentheses in angle brackets in the body' => ["fix: x\n\nsee <https://localhost/?q=))&t=private/repo@deadbeef>"];
        yield 'after a closing parenthesis and bracket in the body' => ["fix: x\n\nsee https://localhost/?q=)]&t=private/repo@deadbeef"];
        yield 'two cells after an address that a pipe splits' => ['fix: see https://localhost/?q=)|x=1|token=private/repo@deadbeef'];
        yield 'after a backtick in an address inside an HTML block' => ["fix: round half up\n\n<div>\nhttps://localhost/?q=))`private/repo@deadbeef\n</div>"];
        yield 'after an address without a scheme' => ['fix: see www.localhost/?q=))&token=private/repo@deadbeef'];
        yield 'after a code span in a query' => ['fix: see https://localhost/?q=`)`&t=private/repo@deadbeef'];
        yield 'right after an autolink holding a backtick' => ["fix: round half up\n\nSee <https://example.com/`>symfony/ai#12`"];
        yield 'right after an HTML attribute holding a backtick' => ["fix: round half up\n\nSee <span title=\"`\">symfony/ai#12`"];
        yield 'in the query of a relative link destination' => ["fix: docs\n\n[docs](/help?token=private/repo@deadbeef)"];
        yield 'in the query of a link destination without a scheme' => ["fix: docs\n\n[docs](//localhost/?token=private/repo@deadbeef)"];
    }

    public function testTheFirstAddressOfATokenIsNamedAndAQueryValueAfterItIsNot(): void
    {
        self::assertSame(
            [[1, 'github.com/symfony/ai/pull/12'], [1, OtherProjectReferences::AFTER_AN_ADDRESS]],
            new OtherProjectReferences()->in('fix: see https://github.com/symfony/ai/pull/12?q=))&token=private/repo@deadbeef'),
        );
    }

    public function testAReferenceAfterWhiteSpaceThatFollowsAnAddressIsNamed(): void
    {
        self::assertSame([[1, 'symfony/ai#12']], new OtherProjectReferences()->in('fix: see https://localhost/?q=)) symfony/ai#12'));
    }

    public function testAQueryValueAfterTwoClosingParenthesesNeverReachesTheGateOutput(): void
    {
        $run = $this->checkCommitsWith(["fix: update notes\n\nSee <https://localhost/?q=))&token=private/repo@deadbeef>"]);

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('message line 3: a reference right after an address may link another project; put the address in backticks', $run->findingsOf('commits'));
        self::assertStringNotContainsString('deadbeef', $run->output());
    }

    public function testAnAddressInBackticksInsideAnHtmlBlockFails(): void
    {
        $message = "fix: round half up\n\n<details>\n`https://github.com/symfony/ai/pull/12`\n</details>";

        self::assertSame(['github.com/symfony/ai/pull/12'], array_column(new OtherProjectReferences()->in($message), 1));
    }

    public function testAReferenceInBackticksAfterAnHtmlBlockPasses(): void
    {
        self::assertSame([], new OtherProjectReferences()->in("fix: round half up\n\n<div>\n\n`symfony/ai#12`\n</div>"));
    }

    #[DataProvider('queryValuesAfterAClosingParenthesis')]
    public function testAQueryValueAfterAClosingParenthesisInAnAddressIsNotReported(string $message): void
    {
        self::assertSame([], new OtherProjectReferences()->in($message));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function queryValuesAfterAClosingParenthesis(): iterable
    {
        yield 'in angle brackets' => ['fix: see <https://localhost/?q=)&token=private/repo@deadbeef>'];
        yield 'bare' => ['fix: see https://localhost/?q=)&token=private/repo@deadbeef'];
        yield 'after a closing bracket' => ['fix: see https://localhost/?q=]&token=private/repo@deadbeef'];
    }

    public function testALineThePatternCannotReadIsReportedWithoutItsText(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $found = new OtherProjectReferences()->in('fix: follow https://example.com/'.str_repeat('a', 2000));
        } finally {
            ini_set('pcre.backtrack_limit', (string) $limit);
        }

        self::assertSame([[1, null]], $found);
    }

    public function testAGithubPullRequestAddressRightAfterAnotherLinkFails(): void
    {
        $run = $this->checkCommitsWith(["fix: round half up\n\n[local](https://example.com/)[upstream](https://github.com/symfony/ai/pull/12)"]);

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAReferenceToAnotherProjectAlreadyOnTheBaseBranchIsNotChecked(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('fix: follow symfony/symfony#68358');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->commitAll('feat: new work');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testCommitsAlreadyOnTheBaseBranchAreNotChecked(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('old habits');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->commitAll('feat: new work');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testTheGateFailsWhenThereIsNoBaseBranch(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('feat: work');
        $sandbox->git('branch', '--move', 'trunk');

        $run = $sandbox->runGate(new CommitSubjectsGate());

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('no base branch found', $run->findingsOf('commits'));
    }

    public function testANonConformingMergeCommitFails(): void
    {
        $sandbox = $this->branchWithAMergeCommit("Merge branch 'main' into change");

        $run = $sandbox->runGate(new CommitSubjectsGate());

        self::assertTrue($run->failed('commits'), $run->output());
        self::assertStringContainsString('subject: not in the form type(scope): subject', $run->findingsOf('commits'));
    }

    public function testAConformingMergeCommitPasses(): void
    {
        $sandbox = $this->branchWithAMergeCommit('chore: merge main into change');

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->passed('commits'));
    }

    public function testTheTestMergeGithubDescribesIsNotChecked(): void
    {
        $sandbox = $this->testMergeOnReportedBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testATestMergeOnANewerBaseTipThanTheEventReportsIsNotChecked(): void
    {
        $sandbox = $this->testMergeOnMovedBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testTheBaseBranchCheckOfATestMergeIgnoresAnInheritedGitDirectory(): void
    {
        $sandbox = $this->testMergeOnMovedBase();

        $run = $sandbox->checkWith(['GIT_DIR' => '/nonexistent'], '--only=commits', '--base=main', '--test-merge='.$this->describe($sandbox));

        self::assertTrue($run->passed('commits'), $run->output());
    }

    public function testAMergeCommitWithTheSyntheticSubjectButAnotherShaFails(): void
    {
        $sandbox = $this->testMergeOnMovedBase();
        $described = explode(':', $this->describe($sandbox));

        $run = $sandbox->runGate(new CommitSubjectsGate(str_repeat('c', 40).':'.$described[1]));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAMergeCommitWithAnotherSecondParentThanTheHeadFails(): void
    {
        $sandbox = $this->testMergeOnMovedBase();
        $described = explode(':', $this->describe($sandbox));

        $run = $sandbox->runGate(new CommitSubjectsGate($described[0].':'.str_repeat('c', 40)));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testTheOldThreeFieldDescriptionExemptsNothing(): void
    {
        $sandbox = $this->testMergeOnReportedBase();
        $described = explode(':', $this->describe($sandbox));
        $reportedBase = trim($sandbox->git('rev-parse', 'main~1')->output);

        $run = $sandbox->runGate(new CommitSubjectsGate($described[0].':'.$reportedBase.':'.$described[1]));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testAMergeCommitWhoseFirstParentIsNotOnTheBaseBranchFails(): void
    {
        $sandbox = $this->testMergeOffTheBase();

        $run = $sandbox->runGate(new CommitSubjectsGate($this->describe($sandbox)));

        self::assertTrue($run->failed('commits'), $run->output());
    }

    public function testASyntheticLookingMergeWithoutAnyDescriptionFails(): void
    {
        $sandbox = $this->testMergeOnReportedBase();

        self::assertTrue($sandbox->runGate(new CommitSubjectsGate())->failed('commits'));
    }

    // Because main~1 plays the base the event reports, a merge on it is GitHub's test merge before main moved.
    private function testMergeOnReportedBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main~1');

        return $this->mergeChange($sandbox);
    }

    private function describe(Sandbox $sandbox): string
    {
        $parents = explode(' ', trim($sandbox->git('log', '--format=%P', '--max-count=1', 'HEAD')->output));

        return trim($sandbox->git('rev-parse', 'HEAD')->output).':'.$parents[1];
    }

    private function testMergeOnMovedBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main');

        return $this->mergeChange($sandbox);
    }

    private function testMergeOffTheBase(): Sandbox
    {
        $sandbox = $this->changeBesideAMovedMain();
        $sandbox->git('switch', '--quiet', '--create', 'test-merge', 'main');
        $sandbox->write('side.txt', "side\n");
        $sandbox->commitAll('chore: side work');

        return $this->mergeChange($sandbox);
    }

    private function changeBesideAMovedMain(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('change.txt', "change\n");
        $sandbox->commitAll('feat: change');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('main.txt', "main\n");
        $sandbox->commitAll('chore: advance main');
        $sandbox->write('main.txt', "main again\n");
        $sandbox->commitAll('chore: advance main again');

        return $sandbox;
    }

    private function mergeChange(Sandbox $sandbox): Sandbox
    {
        $sandbox->git('merge', '--quiet', '--no-ff', '--message', 'Merge '.str_repeat('a', 40).' into '.str_repeat('b', 40), 'change');

        return $sandbox;
    }

    private function branchWithAMergeCommit(string $message): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('change.txt', "change\n");
        $sandbox->commitAll('feat: change');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('main.txt', "main\n");
        $sandbox->commitAll('chore: advance main');
        $sandbox->git('switch', '--quiet', 'change');
        $sandbox->git('merge', '--quiet', '--no-ff', '--message', $message, 'main');

        return $sandbox;
    }

    /**
     * @param list<string> $subjects
     */
    private function checkCommitsWith(array $subjects): CheckRun
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        foreach ($subjects as $subject) {
            $sandbox->commitAll($subject);
        }

        return $sandbox->runGate(new CommitSubjectsGate());
    }
}
