<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\DocsGate;
use Intakt\Gates\DocsLimits;
use Intakt\Gates\DocsListGrowth;
use Intakt\Gates\DocsRatchetFiles;
use Intakt\Gates\DocsRatchetLayout;
use Intakt\Gates\DocsRatchetList;
use Intakt\Gates\DocsRatchetPageFile;
use Intakt\Gates\DocsRatchetValues;
use Intakt\Gates\DocsRenamedPages;
use Intakt\Gates\FencedCodeBlocks;
use Intakt\Gates\MarkdownCodeBlocks;
use Intakt\Gates\MarkdownDelimiterRow;
use Intakt\Gates\MarkdownFencePosition;
use Intakt\Gates\MarkdownLineKind;
use Intakt\Gates\MarkdownLineKinds;
use Intakt\Gates\MarkdownListIndents;
use Intakt\Gates\MarkdownPage;
use Intakt\Gates\MarkdownParagraph;
use Intakt\Gates\MarkdownReader;
use Intakt\Gates\MarkdownTextLines;
use Intakt\Gates\UnneededDocsEntries;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(DocsGate::class)]
#[CoversClass(DocsRatchetList::class)]
#[CoversClass(DocsRatchetPageFile::class)]
#[CoversClass(DocsRatchetValues::class)]
#[CoversClass(DocsRatchetLayout::class)]
#[CoversClass(DocsRatchetFiles::class)]
#[CoversClass(DocsRenamedPages::class)]
#[CoversClass(UnneededDocsEntries::class)]
#[CoversClass(DocsLimits::class)]
#[CoversClass(DocsListGrowth::class)]
#[UsesClass(MarkdownReader::class)]
#[UsesClass(MarkdownCodeBlocks::class)]
#[UsesClass(MarkdownTextLines::class)]
#[UsesClass(MarkdownFencePosition::class)]
#[UsesClass(FencedCodeBlocks::class)]
#[UsesClass(MarkdownPage::class)]
#[UsesClass(MarkdownParagraph::class)]
#[UsesClass(MarkdownLineKind::class)]
#[UsesClass(MarkdownLineKinds::class)]
#[UsesClass(MarkdownListIndents::class)]
#[UsesClass(MarkdownDelimiterRow::class)]
#[UsesClass(Workspace::class)]
final class DocsGateTest extends SandboxTestCase
{
    private const string LISTED_PAGE = 'docs/architecture/long.md';

    public function testATreeWhoseOversizedParagraphsAreListedPasses(): void
    {
        $result = $this->listedTree()->gateResult($this->gate());

        self::assertSame([], $result->findings);
    }

    public function testBinCheckRunsTheDocsGate(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/architecture/new.md', $this->words(81, 'fresh')."\n");

        $run = $sandbox->check('--only=docs');

        self::assertTrue($run->failed('docs'), $run->output());
        self::assertStringContainsString('docs/architecture/new.md:1: paragraph of 81 words', $run->findingsOf('docs'));
    }

    public function testWithoutGitHistoryTheTargetBranchComparisonIsSkippedWithANote(): void
    {
        $run = $this->listedTree()->runGate($this->gate());

        self::assertTrue($run->passed('docs'), $run->output());
        self::assertStringContainsString('no git history', $run->noteOf('docs'));
    }

    public function testAParagraphOverTheLimitFailsNamingFileLineAndLimit(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/architecture/new.md', "# New\n\n".$this->words(81, 'fresh')."\n");

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('docs/architecture/new.md:3: paragraph of 81 words, over the limit of 80 words per paragraph', $findings[0]);
        self::assertStringContainsString('split it or cut words', $findings[0]);
    }

    public function testAParagraphOfExactlyTheLimitPasses(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/architecture/new.md', $this->words(80, 'fresh')."\n");

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAnOversizedParagraphInTheReadmeFails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', $this->words(81, 'fresh')."\n");

        self::assertStringStartsWith('README.md:1: paragraph of 81 words', $sandbox->gateResult($this->gate())->findings[0] ?? '');
    }

    public function testAnOversizedParagraphInAPageWhoseNameHoldsANewlineFails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write("docs/long\nname.md", $this->words(81, 'fresh')."\n");

        self::assertStringStartsWith("docs/long\nname.md:1: paragraph of 81 words", $sandbox->gateResult($this->gate())->findings[0] ?? '');
    }

    public function testMarkdownOutsideDocsAndTheReadmeIsNotMeasured(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('upstream/a/README.md', $this->words(81, 'fresh')."\n");

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageOverTheLimitInUserDocsFailsNamingFileAndLimit(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/user/10-long.md', $this->page(1501));

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('docs/user/10-long.md: page of 1501 words, over the limit of 1500 words per page in docs/user/ and docs/guide/', $findings[0]);
        self::assertStringContainsString('split it into pages or cut words', $findings[0]);
    }

    public function testAPageOverTheLimitInTheGuideFails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/guide/long.md', $this->page(1501));

        self::assertStringStartsWith('docs/guide/long.md: page of 1501 words', $sandbox->gateResult($this->gate())->findings[0] ?? '');
    }

    public function testAPageOfExactlyTheLimitPasses(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/guide/long.md', $this->page(1500));

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageOutsideUserAndGuideHasNoPageLimit(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/architecture/big.md', $this->page(2251));

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAListedPageWithinItsCeilingPasses(): void
    {
        $sandbox = $this->listedTree(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1501));

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAListedPageThatGrowsPastItsCeilingFails(): void
    {
        $sandbox = $this->listedTree(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1501)."\nMore.\n");

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('docs/guide/long.md: page of 1502 words, over its ceiling of 1501 words in ratchet/docs/docs/guide/long.md.json and the limit of 1500 words per page', $findings[0]);
    }

    public function testAChangedListedParagraphFailsBecauseItsKeyNoLongerMatches(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'changed')."\n");

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertStringStartsWith(self::LISTED_PAGE.':3: paragraph of 90 words, over the limit of 80', $findings[0] ?? '');
        self::assertStringContainsString('paragraph '.$this->key($this->words(90, 'listed')).' of '.self::LISTED_PAGE.' is no longer on the page', implode("\n", $findings));
    }

    public function testDeletingTheListFails(): void
    {
        $sandbox = $this->listedTree();
        unlink($sandbox->root.'/ratchet/docs/cleanup.json');

        self::assertSame(['ratchet/docs/cleanup.json: missing; this list of oversized paragraphs and pages may only shrink, restore it from the target branch'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAnEmptyListPassesOnDocumentationWithinTheLimits(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('README.md', "Short documentation.\n");
        $this->writeList($sandbox, []);

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAnEmptyListFailsOnAnOversizedParagraph(): void
    {
        $sandbox = $this->listedTree();
        $this->writeList($sandbox, []);

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith(self::LISTED_PAGE.':', $findings[0]);
        self::assertStringContainsString('paragraph of 90 words, over the limit of 80 words', $findings[0]);
    }

    public function testAWrappedLineThatStartsWithALaterNumberStaysInItsParagraph(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', $this->words(44, 'Words')." before\n2. ".$this->words(44, 'words')." after.\n");

        self::assertSame(['README.md:1: paragraph of 91 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAnIndentedMarkerAfterProseStaysInItsParagraph(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', $this->words(44, 'words')."\n    1. ".$this->words(44, 'words')."\n");

        self::assertSame(['README.md:1: paragraph of 89 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testALaterNumberRightAfterAQuotedParagraphStaysInIt(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', '> '.$this->words(44, 'words')."\n2. ".$this->words(44, 'words')."\n");

        self::assertSame(['README.md:1: paragraph of 89 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAMarkerThatContinuesAParagraphOpensNoFence(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', "Intro to the documentation.\n2. ~~~\n   ".$this->words(81, 'words')."\n");

        self::assertSame(['README.md:1: paragraph of 86 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAMarkerThatContinuesAQuotedParagraphOpensNoFence(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', "> Intro to the documentation.\n2. ~~~\n   ".$this->words(81, 'words')."\n");

        self::assertSame(['README.md:1: paragraph of 86 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testALaterNumberAfterALazyLineOfAnItemOpensAFenceThatEndsWithTheItem(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', "1. Item\nlazy\n2. ~~~\n   code\n\n".$this->words(81, 'words')."\n");

        self::assertSame(['README.md:6: paragraph of 81 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageThatIsNotValidUtf8Fails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('README.md', $this->words(81, 'extra')."\xff\n");

        self::assertSame(['README.md is not valid UTF-8'], $sandbox->gateResult($this->gate())->findings);
    }

    #[DataProvider('malformedFiles')]
    public function testAMalformedListFileFailsWithAFindingNamingItNotAnError(string $path, string $content): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write($path, $content);

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith($path.': malformed, expected '.DocsRatchetList::SHAPE, $findings[0]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function malformedFiles(): array
    {
        $cleanup = 'ratchet/docs/cleanup.json';
        $page = 'ratchet/docs/docs/a.md.json';

        return [
            'a cleanup file that is not JSON' => [$cleanup, '{"cleanup":'],
            'a cleanup file that is not an object' => [$cleanup, '[1, 2]'],
            'a cleanup file without the issue' => [$cleanup, '{}'],
            'a cleanup file with another key' => [$cleanup, '{"cleanup": "#1", "paragraphs": {}}'],
            'a cleanup issue without its hash' => [$cleanup, '{"cleanup": "4053"}'],
            'a cleanup issue that is a number' => [$cleanup, '{"cleanup": 4053}'],
            'a cleanup issue of zero' => [$cleanup, '{"cleanup": "#0"}'],
            'a page file that is not JSON' => [$page, '{"pages":'],
            'a page file that is a JSON list' => [$page, '[90]'],
            'a page file without entries' => [$page, '{}'],
            'a page file with an unknown key' => [$page, '{"pages": 1600, "summaries": {}}'],
            'a page file whose paragraphs are empty' => [$page, '{"paragraphs": {}}'],
            'a page file whose paragraphs are a list' => [$page, '{"paragraphs": [90]}'],
            'a key that is not 16 hex characters' => [$page, '{"paragraphs": {"0123456789ABCDEF": 90}}'],
            'a key with a trailing newline' => [$page, '{"paragraphs": {"0123456789abcdef\n": 90}}'],
            'a paragraph count that is not a number' => [$page, '{"paragraphs": {"0123456789abcdef": "90"}}'],
            'a page count of zero' => [$page, '{"pages": 0}'],
            'a page count that is a list' => [$page, '{"pages": []}'],
            'a page count that is null' => [$page, '{"pages": null}'],
            'a page count that is null beside paragraphs' => [$page, '{"pages": null, "paragraphs": {"0123456789abcdef": 90}}'],
            'a file whose path is not a Markdown page' => ['ratchet/docs/docs/a.txt.json', '{"pages": 1600}'],
            'a file directly under the folder' => ['ratchet/docs/notes.json', '{"pages": 1600}'],
        ];
    }

    public function testAListFileWithoutItsCleanupFileFails(): void
    {
        $sandbox = $this->listedTree();
        unlink($sandbox->root.'/ratchet/docs/cleanup.json');

        self::assertStringStartsWith('ratchet/docs/cleanup.json: missing', $sandbox->gateResult($this->gate())->findings[0] ?? '');
    }

    public function testTheLegacySingleFileListIsStillReadUntilTheListIsSplit(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        $sandbox->write('ratchet/docs.json', $this->legacyJson($this->listedParagraph()));

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAMalformedLegacyListFailsNamingItsFile(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('ratchet/docs.json', '{"pages": {"1": 100}}');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs.json: malformed, expected {"cleanup": "#<issue>", "paragraphs": {"<page>.md"', $findings[0]);
    }

    public function testAStaleKeyInTheLegacyListNamesItsFile(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('ratchet/docs.json', $this->legacyJson(['docs/architecture/gone.md' => ['00000000000000aa' => 90]]));

        self::assertSame(['ratchet/docs.json: page docs/architecture/gone.md no longer exists; remove its entry'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testACopyOfAListedParagraphOnTheSamePageFails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n\n".$this->words(90, 'listed')."\n");

        self::assertSame([self::LISTED_PAGE.':5: paragraph of 90 words, over the limit of 80 words per paragraph; split it or cut words'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAnUnreadableListOnTheTargetBranchFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $blob = trim($sandbox->git('rev-parse', 'main:ratchet/docs/'.self::LISTED_PAGE.'.json')->output);
        unlink($sandbox->root.'/.git/objects/'.substr($blob, 0, 2).'/'.substr($blob, 2));
        $sandbox->write('docs/architecture/new.md', $this->words(81, 'fresh')."\n");
        $this->writeList($sandbox, [...$this->listedParagraph(), 'docs/architecture/new.md' => [$this->key($this->words(81, 'fresh')) => 81]]);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs on the target branch: unreadable', $findings[0]);
    }

    public function testAListedKeyOfOnlyDigitsIsRead(): void
    {
        $list = DocsRatchetList::fromJson('{"cleanup": "#1", "paragraphs": {"docs/a.md": {"1234567890123456": 90}}, "pages": {}}');

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', '1234567890123456'));
        self::assertSame('#1', $list->cleanup);
    }

    public function testAStaleKeyFailsWhileTheTargetBranchHasNoGate(): void
    {
        $sandbox = $this->changeOnAMainWithoutTheGate(['docs/architecture/gone.md' => ['00000000000000aa' => 90]]);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertSame(['ratchet/docs/docs/architecture/gone.md.json: page docs/architecture/gone.md no longer exists; delete this file, or move it to the new path of the page if it was renamed'], $findings);
    }

    public function testALooseCeilingFailsWhileTheTargetBranchHasNoGate(): void
    {
        $sandbox = $this->changeOnAMainWithoutTheGate([], ['docs/guide/long.md' => 1600]);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertSame(['ratchet/docs/docs/guide/long.md.json: page docs/guide/long.md lists 1600 words but has 1501; lower it to 1501'], $findings);
    }

    public function testAKeyWhoseParagraphIsWithinTheLimitFails(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('docs/architecture/short.md', $this->words(10, 'short')."\n");
        $this->writeList($sandbox, [...$this->listedParagraph(), 'docs/architecture/short.md' => [$this->key($this->words(10, 'short')) => 10]]);

        self::assertSame(['ratchet/docs/docs/architecture/short.md.json: paragraph '.$this->key($this->words(10, 'short')).' of docs/architecture/short.md has 10 words, within the limit of 80; remove its key'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testALooseParagraphCeilingFails(): void
    {
        $sandbox = $this->listedTree();
        $this->writeList($sandbox, [self::LISTED_PAGE => [$this->key($this->words(90, 'listed')) => 95]]);

        self::assertSame(['ratchet/docs/'.self::LISTED_PAGE.'.json: paragraph '.$this->key($this->words(90, 'listed')).' of '.self::LISTED_PAGE.' lists 95 words but has 90; lower it to 90'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAParagraphCeilingBelowItsWordsFails(): void
    {
        $sandbox = $this->listedTree();
        $this->writeList($sandbox, [self::LISTED_PAGE => [$this->key($this->words(90, 'listed')) => 85]]);

        self::assertSame([self::LISTED_PAGE.':3: paragraph of 90 words, over its ceiling of 85 words in ratchet/docs/'.self::LISTED_PAGE.'.json and the limit of 80 words per paragraph; split it or cut words to at most 85'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageEntryWithinThePageLimitFails(): void
    {
        $sandbox = $this->listedTree(['docs/guide/short.md' => 1600]);
        $sandbox->write('docs/guide/short.md', "Two words.\n");

        self::assertSame(['ratchet/docs/docs/guide/short.md.json: page docs/guide/short.md has 2 words, within the limit of 1500; remove its entry'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageEntryWithoutAPageLimitFails(): void
    {
        $sandbox = $this->listedTree(['docs/architecture/big.md' => 2251]);
        $sandbox->write('docs/architecture/big.md', $this->page(2251));

        self::assertSame(['ratchet/docs/docs/architecture/big.md.json: page docs/architecture/big.md has no page limit (only pages under docs/user/ and docs/guide/ do); remove its entry'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAListThatGrewAgainstTheTargetBranchFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write('docs/architecture/new.md', $this->words(81, 'fresh')."\n");
        $this->writeList($sandbox, [...$this->listedParagraph(), 'docs/architecture/new.md' => [$this->key($this->words(81, 'fresh')) => 81]]);
        $sandbox->commitAll('docs: add a page');

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json: paragraph '.$this->key($this->words(81, 'fresh')).' of docs/architecture/new.md is not on the target branch\'s list; the list may only shrink, so bring the paragraph within 80 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testARaisedPageCeilingAgainstTheTargetBranchFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1501)."\nMore.\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/long.md' => 1502]);
        $sandbox->commitAll('docs: grow the page');

        self::assertSame(['ratchet/docs/docs/guide/long.md.json: page docs/guide/long.md rose from 1501 to 1502 words; the list may only shrink, so cut the page to at most 1501 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAListThatShrankAgainstTheTargetBranchPasses(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1500));
        $this->writeList($sandbox, $this->listedParagraph());
        $sandbox->commitAll('docs: shorten the page');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAnotherCleanupIssueAgainstTheTargetBranchFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $this->writeCleanup($sandbox, '#2');
        $sandbox->commitAll('chore: swap the cleanup issue');

        self::assertSame(['ratchet/docs/cleanup.json: the cleanup issue changed from #1 to #2; the list may only shrink, so keep #1'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMalformedListOnTheTargetBranchFails(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('ratchet/docs/cleanup.json', '{"pages": {"1": 100}}');
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $this->writeListedTree($sandbox);
        $sandbox->commitAll('feat: add the gate');

        self::assertSame(['ratchet/docs/cleanup.json on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPageFileThatIsNewAgainstTheTargetBranchIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write('docs/architecture/new.md', $this->words(81, 'fresh')."\n");
        $sandbox->write('ratchet/docs/docs/architecture/new.md.json', json_encode(['paragraphs' => [$this->key($this->words(81, 'fresh')) => 81]], JSON_THROW_ON_ERROR));
        $sandbox->commitAll('docs: add a page');

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/docs/architecture/new.md.json: paragraph', $findings[0]);
    }

    public function testARenamedPageWhoseFileStaysAtTheOldPathFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->run('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $sandbox->commitAll('docs: rename the page');

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertContains('ratchet/docs/'.self::LISTED_PAGE.'.json: page '.self::LISTED_PAGE.' no longer exists; delete this file, or move it to the new path of the page if it was renamed', $findings);
    }

    public function testARenamedPageWhoseFileMovedWithItPasses(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate(['docs/guide/long.md' => 1501]);
        $sandbox->git('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $sandbox->git('mv', 'ratchet/docs/'.self::LISTED_PAGE.'.json', 'ratchet/docs/docs/architecture/renamed.md.json');
        $sandbox->git('mv', 'docs/guide/long.md', 'docs/guide/renamed.md');
        $sandbox->git('mv', 'ratchet/docs/docs/guide/long.md.json', 'ratchet/docs/docs/guide/renamed.md.json');
        $sandbox->commitAll('docs: rename the pages');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testARenamedPageThatGrewOnTheWayStillFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate(['docs/guide/long.md' => 1501]);
        $sandbox->git('mv', 'docs/guide/long.md', 'docs/guide/renamed.md');
        $sandbox->write('docs/guide/renamed.md', $this->page(1501)."\nMore.\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/renamed.md' => 1502]);
        $sandbox->commitAll('docs: rename and grow the page');

        self::assertSame(['ratchet/docs/docs/guide/renamed.md.json: page docs/guide/renamed.md rose from 1501 to 1502 words; the list may only shrink, so cut the page to at most 1501 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedFileWhosePageWasNotRenamedIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write('docs/architecture/other.md', "# Long\n\n".$this->words(90, 'listed')."\n");
        $sandbox->git('mv', 'ratchet/docs/'.self::LISTED_PAGE.'.json', 'ratchet/docs/docs/architecture/other.md.json');
        $sandbox->commitAll('docs: move the list file to another page');

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertContains('ratchet/docs/docs/architecture/other.md.json: paragraph '.$this->key($this->words(90, 'listed')).' of docs/architecture/other.md is not on the target branch\'s list; the list may only shrink, so bring the paragraph within 80 words instead', $findings);
    }

    public function testAPageRenamedWithItsFileBeforeStagingPasses(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->run('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $sandbox->run('mv', 'ratchet/docs/'.self::LISTED_PAGE.'.json', 'ratchet/docs/docs/architecture/renamed.md.json');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPageRenamedAndShortenedInOneCommitWithItsFilePasses(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n\n".str_repeat($this->words(60, 'extra')."\n\n", 12));
        $sandbox->commitAll('docs: lengthen the page');
        $sandbox->git('branch', '--force', 'main', 'HEAD');
        $sandbox->git('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $sandbox->git('mv', 'ratchet/docs/'.self::LISTED_PAGE.'.json', 'ratchet/docs/docs/architecture/renamed.md.json');
        $sandbox->write('docs/architecture/renamed.md', $this->words(90, 'listed')."\n");
        $sandbox->commitAll('docs: rename and shorten the page');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAFileMovedFromADeletedPageToAPageOnTheTargetBranchIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write('docs/architecture/other.md', "# Other\n\nShort.\n");
        $sandbox->commitAll('docs: add another page');
        $sandbox->git('branch', '--force', 'main', 'HEAD');
        $sandbox->git('rm', '--quiet', self::LISTED_PAGE);
        $sandbox->write('docs/architecture/other.md', "# Other\n\n".$this->words(90, 'listed')."\n");
        $sandbox->git('mv', 'ratchet/docs/'.self::LISTED_PAGE.'.json', 'ratchet/docs/docs/architecture/other.md.json');
        $sandbox->commitAll('docs: move the paragraph to another page');

        self::assertSame(['ratchet/docs/docs/architecture/other.md.json: paragraph '.$this->key($this->words(90, 'listed')).' of docs/architecture/other.md is not on the target branch\'s list; the list may only shrink, so bring the paragraph within 80 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedFileWithAKeyItsOldFileLackedIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->git('rm', '--quiet', self::LISTED_PAGE);
        $sandbox->write('docs/architecture/renamed.md', $this->words(90, 'listed')."\n\n".$this->words(85, 'grown')."\n");
        $this->writeList($sandbox, ['docs/architecture/renamed.md' => [$this->key($this->words(90, 'listed')) => 90, $this->key($this->words(85, 'grown')) => 85]]);
        $sandbox->commitAll('docs: rename the page and add a long paragraph');

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('ratchet/docs/docs/architecture/renamed.md.json: paragraph '.$this->key($this->words(90, 'listed')).' of docs/architecture/renamed.md is not on the target branch', $findings[0]);
    }

    public function testANewLinkUnderTheRatchetDirectoryIsRefused(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->symlink('ratchet/docs/docs/link.md.json', 'missing');
        $sandbox->commitAll('docs: add a link as a page file');

        self::assertSame([DocsRatchetList::malformedFinding('ratchet/docs/docs/link.md.json')], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testALinkUnderTheRatchetDirectoryOnTheTargetBranchIsMalformedThere(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->symlink('ratchet/docs/docs/link.md.json', 'missing');
        $sandbox->commitAll('docs: add a link as a page file');
        $sandbox->git('switch', '--quiet', '--create', 'later');
        $sandbox->run('rm', 'ratchet/docs/docs/link.md.json');

        self::assertSame(['ratchet/docs/docs/link.md.json on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPageRenamedOntoAListedPathKeepsTheEntriesOfThatPath(): void
    {
        $base = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#1"}',
            'ratchet/docs/docs/a.md.json' => '{"pages": 1600}',
            'ratchet/docs/docs/b.md.json' => '{"pages": 1700}',
        ]);
        self::assertInstanceOf(DocsRatchetList::class, $base);

        $renamed = $base->withRenamedPages(['docs/a.md' => 'docs/b.md', 'docs/c.md' => 'docs/d.md']);

        self::assertSame(['docs/a.md' => 1600, 'docs/b.md' => 1700], $renamed->pages);
    }

    public function testARenamedPageIsPairedWithTheOldFileWhoseCountsHold(): void
    {
        $base = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#1"}',
            'ratchet/docs/docs/a.md.json' => '{"pages": 1600}',
            'ratchet/docs/docs/b.md.json' => '{"pages": 1700}',
        ]);
        $head = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#1"}',
            'ratchet/docs/docs/d.md.json' => '{"pages": 1650}',
        ]);
        self::assertInstanceOf(DocsRatchetList::class, $base);
        self::assertInstanceOf(DocsRatchetList::class, $head);
        $text = $this->page(1501);
        $reader = $this->gateReader();

        $renamed = new DocsRenamedPages($base, $head, ['docs/d.md' => $reader->pageOf('docs/d.md', $text)])->between(
            ['docs/d.md'],
            ['docs/a.md' => $reader->pageOf('docs/a.md', $text), 'docs/b.md' => $reader->pageOf('docs/b.md', $text)],
        );

        self::assertSame(['docs/b.md' => 'docs/d.md'], $renamed);
    }

    public function testANewGuideWithAPagesOnlyFileDoesNotInheritADeletedGuidesCeiling(): void
    {
        $sandbox = $this->changeOnAMainWithGuides(['docs/guide/old.md' => $this->page(1530)], ['docs/guide/old.md' => 1530]);
        $sandbox->git('rm', '--quiet', 'docs/guide/old.md', 'ratchet/docs/docs/guide/old.md.json');
        $sandbox->write('docs/guide/new.md', $this->page(1530, 'other'));
        $sandbox->write('ratchet/docs/docs/guide/new.md.json', '{"pages": 1530}');
        $sandbox->commitAll('docs: delete one guide and add an unrelated one');

        self::assertSame(['ratchet/docs/docs/guide/new.md.json: page docs/guide/new.md is not on the target branch\'s list; the list may only shrink, so cut the page to at most 1500 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPagesOnlyGuideMovedUnchangedKeepsItsCeiling(): void
    {
        $sandbox = $this->changeOnAMainWithGuides(['docs/guide/old.md' => $this->page(1530)], ['docs/guide/old.md' => 1530]);
        $this->moveGuide($sandbox, 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->commitAll('docs: move the guide');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedPagesOnlyGuideThatKeepsHalfItsParagraphsKeepsItsCeiling(): void
    {
        $sandbox = $this->changeOnAMainWithGuides(['docs/guide/old.md' => $this->guide(20, 0)], ['docs/guide/old.md' => 1520]);
        $this->moveGuide($sandbox, 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->write('docs/guide/moved.md', $this->guide(10, 10));
        $sandbox->commitAll('docs: move the guide and rewrite half of it');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedPagesOnlyGuideThatKeepsLessThanHalfItsParagraphsIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithGuides(['docs/guide/old.md' => $this->guide(20, 0)], ['docs/guide/old.md' => 1520]);
        $this->moveGuide($sandbox, 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->write('docs/guide/moved.md', $this->guide(9, 11));
        $sandbox->commitAll('docs: move the guide and rewrite most of it');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json: page docs/guide/moved.md is not on the target branch\'s list; the list may only shrink, so cut the page to at most 1500 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testTwoRenamedGuidesWhoseCountsBothHoldEachKeepTheirOwnCeiling(): void
    {
        $sandbox = $this->changeOnAMainWithGuides(
            ['docs/guide/a.md' => $this->page(1700), 'docs/guide/b.md' => $this->page(1600)],
            ['docs/guide/a.md' => 1700, 'docs/guide/b.md' => 1600],
        );
        $this->moveGuide($sandbox, 'docs/guide/a.md', 'docs/guide/d.md');
        $this->moveGuide($sandbox, 'docs/guide/b.md', 'docs/guide/c.md');
        $sandbox->commitAll('docs: rename both guides');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testATreeWithoutTheCleanupFileFailsOnceTheTargetBranchIsSplitEvenWithTheLegacyFile(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $this->writeListedTree($sandbox);
        $sandbox->write('ratchet/docs.json', $this->legacyJson($this->listedParagraph()));
        $sandbox->commitAll('chore: start with both layouts');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->git('rm', '--quiet', '-r', 'ratchet/docs');
        $sandbox->commitAll('chore: delete the split list');

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/cleanup.json: missing', $findings[0]);
    }

    public function testTheLegacyFileIsStillReadWhileTheTargetBranchHasNoSplitFile(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        $sandbox->write('ratchet/docs.json', $this->legacyJson($this->listedParagraph()));
        $sandbox->commitAll('chore: start with the legacy list');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testTheCommittedSampleOfTheSplitListPasses(): void
    {
        $sandbox = $this->sandboxWith('docs-ratchet-split-sample');

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testTheLegacyListIsIgnoredOnceTheSplitFilesExist(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('ratchet/docs.json', '{"not": "a list"}');

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testTwoBranchesThatEachRemoveAKeyOfAnotherPageMergeWithoutConflict(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $first = 'docs/architecture/first.md';
        $second = 'docs/architecture/second.md';
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->write($first, $this->words(90, 'first')."\n");
        $sandbox->write($second, $this->words(90, 'second')."\n");
        $this->writeList($sandbox, [$first => [$this->key($this->words(90, 'first')) => 90], $second => [$this->key($this->words(90, 'second')) => 90]]);
        $sandbox->commitAll('chore: start');

        $sandbox->git('switch', '--quiet', '--create', 'shorten-first');
        $sandbox->write($first, $this->words(80, 'first')."\n");
        unlink($sandbox->root.'/ratchet/docs/'.$first.'.json');
        $sandbox->commitAll('docs: shorten the first page');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->git('switch', '--quiet', '--create', 'shorten-second');
        $sandbox->write($second, $this->words(80, 'second')."\n");
        unlink($sandbox->root.'/ratchet/docs/'.$second.'.json');
        $sandbox->commitAll('docs: shorten the second page');

        $merge = $sandbox->git('merge', '--no-edit', 'shorten-first');

        self::assertTrue($merge->succeeded(), $merge->output);
        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testASplitListOnTheBranchIsComparedWithTheLegacyListOnTheTargetBranch(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        $sandbox->write('ratchet/docs.json', $this->legacyJson($this->listedParagraph()));
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        unlink($sandbox->root.'/ratchet/docs.json');
        $this->writeList($sandbox, $this->listedParagraph());
        $sandbox->commitAll('refactor: split the list');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testATreeWithGitButNoTargetBranchFails(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();

        self::assertSame(['no base branch found, pass --base=<ref>'], $sandbox->gateResult($this->gate(), 'missing')->findings);
    }

    /**
     * @param array<string, int> $pages
     */
    private function listedTree(array $pages = []): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $this->writeListedTree($sandbox, $pages);

        return $sandbox;
    }

    private function gate(): DocsGate
    {
        return new DocsGate($this->gateReader());
    }

    private function gateReader(): MarkdownReader
    {
        return new MarkdownReader(new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents()));
    }

    /**
     * @param array<string, int> $pages
     */
    private function writeListedTree(Sandbox $sandbox, array $pages = []): void
    {
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        $this->writeList($sandbox, $this->listedParagraph(), $pages);
    }

    /**
     * @param array<string, array<string, int>> $paragraphs
     * @param array<string, int>                $pages
     */
    private function changeOnAMainWithoutTheGate(array $paragraphs, array $pages = []): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $this->writeListedTree($sandbox);
        $sandbox->write('docs/guide/long.md', $this->page(1501));
        $this->writeList($sandbox, [...$this->listedParagraph(), ...$paragraphs], ['docs/guide/long.md' => 1501, ...$pages]);
        $sandbox->commitAll('feat: add the docs gate');

        return $sandbox;
    }

    /**
     * @param array<string, int> $pages
     */
    private function changeOnAMainWithTheGate(array $pages = []): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $this->writeListedTree($sandbox, $pages);

        foreach (array_keys($pages) as $page) {
            $sandbox->write($page, $this->page(1501));
        }

        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        return $sandbox;
    }

    /**
     * @param array<string, string> $texts
     * @param array<string, int>    $ceilings
     */
    private function changeOnAMainWithGuides(array $texts, array $ceilings): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $this->writeListedTree($sandbox, $ceilings);

        foreach ($texts as $path => $text) {
            $sandbox->write($path, $text);
        }

        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        return $sandbox;
    }

    private function moveGuide(Sandbox $sandbox, string $from, string $to): void
    {
        $sandbox->git('mv', $from, $to);
        $sandbox->git('mv', 'ratchet/docs/'.$from.'.json', 'ratchet/docs/'.$to.'.json');
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function listedParagraph(): array
    {
        return [self::LISTED_PAGE => [$this->key($this->words(90, 'listed')) => 90]];
    }

    /**
     * @param array<string, array<string, int>> $paragraphs
     * @param array<string, int>                $pages
     */
    private function legacyJson(array $paragraphs, array $pages = []): string
    {
        return json_encode(['cleanup' => '#1', 'paragraphs' => (object) $paragraphs, 'pages' => (object) $pages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    // Because a test changes the list as a whole, the old files go before the new ones are written.
    /**
     * @param array<string, array<string, int>> $paragraphs
     * @param array<string, int>                $pages
     */
    private function writeList(Sandbox $sandbox, array $paragraphs, array $pages = []): void
    {
        $sandbox->run('rm', '-rf', 'ratchet/docs');
        $this->writeCleanup($sandbox, '#1');

        foreach (array_unique([...array_keys($paragraphs), ...array_keys($pages)]) as $page) {
            $entries = [];

            if (isset($paragraphs[$page])) {
                $entries['paragraphs'] = (object) $paragraphs[$page];
            }

            if (isset($pages[$page])) {
                $entries['pages'] = $pages[$page];
            }

            $sandbox->write('ratchet/docs/'.$page.'.json', json_encode($entries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }
    }

    private function writeCleanup(Sandbox $sandbox, string $issue): void
    {
        $sandbox->write('ratchet/docs/cleanup.json', json_encode(['cleanup' => $issue], JSON_THROW_ON_ERROR));
    }

    private function key(string $text): string
    {
        return new MarkdownParagraph($text, 0, 1)->key();
    }

    private function words(int $count, string $word): string
    {
        return implode(' ', array_fill(0, $count, $word));
    }

    // Because only the page limit is under test, the words go into paragraphs that each stay within the paragraph limit.
    private function page(int $words, string $word = 'step'): string
    {
        $paragraphs = array_map(static fn (array $chunk): string => implode(' ', $chunk), array_chunk(array_fill(0, $words - 1, $word), 79));

        return "# Page\n\n".implode("\n\n", $paragraphs)."\n";
    }

    // Because the share of paragraphs a moved guide keeps is under test, every paragraph has its own text: $kept from the old guide, $rewritten new.
    private function guide(int $kept, int $rewritten): string
    {
        $paragraphs = [];

        for ($index = 0; $index < $kept + $rewritten; ++$index) {
            $paragraphs[] = $this->words(76, ($index < $kept ? 'kept' : 'new').str_repeat('x', $index + 1));
        }

        return implode("\n\n", $paragraphs)."\n";
    }
}
