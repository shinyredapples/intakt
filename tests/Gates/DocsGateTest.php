<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\DocsGate;
use Intakt\Gates\DocsLegacyBaseFile;
use Intakt\Gates\DocsLimits;
use Intakt\Gates\DocsListFiles;
use Intakt\Gates\DocsListGrowth;
use Intakt\Gates\DocsRatchetList;
use Intakt\Gates\DocsRenamedPages;
use Intakt\Gates\DocsRenamePairing;
use Intakt\Gates\DocsSplitFiles;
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
use Intakt\Gates\TreeFiles;
use Intakt\Gates\UnneededDocsEntries;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;

#[CoversClass(DocsGate::class)]
#[CoversClass(DocsRatchetList::class)]
#[CoversClass(UnneededDocsEntries::class)]
#[CoversClass(DocsLimits::class)]
#[CoversClass(DocsListGrowth::class)]
#[CoversClass(DocsListFiles::class)]
#[CoversClass(DocsSplitFiles::class)]
#[CoversClass(DocsRenamedPages::class)]
#[CoversClass(DocsRenamePairing::class)]
#[CoversClass(TreeFiles::class)]
#[CoversClass(DocsLegacyBaseFile::class)]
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
        new Filesystem()->remove($sandbox->root.'/ratchet/docs');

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

    /**
     * @param array<string, string> $files
     */
    #[DataProvider('malformedLists')]
    public function testAMalformedListFailsWithAFindingNotAnError(array $files): void
    {
        $sandbox = $this->listedTree();

        foreach ($files as $path => $contents) {
            $sandbox->write($path, $contents);
        }

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed, expected '.DocsRatchetList::SHAPE, $findings[0]);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function malformedLists(): array
    {
        $page = 'ratchet/docs/docs/a.md.json';

        return [
            'a page file that is not JSON' => [[$page => '{"paragraphs":']],
            'a page file that is a list' => [[$page => '[1, 2]']],
            'a paragraphs entry that is a list' => [[$page => '{"paragraphs": []}']],
            'a page file with an unknown key' => [[$page => '{"paragraphs": {}, "summaries": {}}']],
            'a file that is not a Markdown page' => [['ratchet/docs/docs/a.txt.json' => '{"pages": 1600}']],
            'a file that is not a JSON file' => [['ratchet/docs/docs/a.md' => '{"pages": 1600}']],
            'a numeric page name' => [['ratchet/docs/1.json' => '{"pages": 1600}']],
            'a key that is not 16 hex characters' => [[$page => '{"paragraphs": {"0123456789ABCDEF": 90}}']],
            'a key with a trailing newline' => [[$page => '{"paragraphs": {"0123456789abcdef\n": 90}}']],
            'a count that is not a number' => [[$page => '{"pages": "1600"}']],
            'a count of zero' => [[$page => '{"pages": 0}']],
            'no cleanup issue' => [['ratchet/docs/cleanup.json' => '{}']],
            'a cleanup issue without its hash' => [['ratchet/docs/cleanup.json' => '{"cleanup": "4053"}']],
            'a cleanup issue that is a number' => [['ratchet/docs/cleanup.json' => '{"cleanup": 4053}']],
            'a cleanup issue of zero' => [['ratchet/docs/cleanup.json' => '{"cleanup": "#0"}']],
            'a cleanup file with another key' => [['ratchet/docs/cleanup.json' => '{"cleanup": "#1", "pages": 1}']],
        ];
    }

    public function testATreeWithoutItsCleanupFileFailsAsMalformed(): void
    {
        $sandbox = $this->listedTree();
        unlink($sandbox->root.'/ratchet/docs/cleanup.json');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testTheFormerSharedListFileAloneIsNoListAndFailsAsMissing(): void
    {
        $sandbox = $this->listedTree();
        new Filesystem()->remove($sandbox->root.'/ratchet/docs');
        $sandbox->write('ratchet/docs.json', '{"cleanup": "#1", "paragraphs": {"'.self::LISTED_PAGE.'": {"'.$this->key($this->words(90, 'listed')).'": 90}}, "pages": {}}');

        self::assertSame(['ratchet/docs/cleanup.json: missing; this list of oversized paragraphs and pages may only shrink, restore it from the target branch'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPlainFileInPlaceOfTheListFolderFailsAsMalformed(): void
    {
        $sandbox = $this->listedTree();
        new Filesystem()->remove($sandbox->root.'/ratchet/docs');
        $sandbox->write('ratchet/docs', 'placeholder');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testTheCommittedSplitSamplePasses(): void
    {
        self::assertSame([], $this->sandboxWith('docs-ratchet-split')->gateResult($this->gate())->findings);
    }

    public function testALinkedListFolderIsNotFollowed(): void
    {
        $outside = $this->listedTree();
        $sandbox = $this->listedTree();
        new Filesystem()->remove($sandbox->root.'/ratchet/docs');
        $sandbox->symlink('ratchet/docs', $outside->root.'/ratchet/docs');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testALinkedRatchetFolderIsNotFollowed(): void
    {
        $outside = $this->listedTree();
        $sandbox = $this->listedTree();
        new Filesystem()->remove($sandbox->root.'/ratchet');
        $sandbox->symlink('ratchet', $outside->root.'/ratchet');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testALinkedFileInTheListFolderIsNotFollowed(): void
    {
        $outside = $this->listedTree();
        $sandbox = $this->listedTree();
        unlink($sandbox->root.'/ratchet/docs/'.self::LISTED_PAGE.'.json');
        $sandbox->symlink('ratchet/docs/'.self::LISTED_PAGE.'.json', $outside->root.'/ratchet/docs/'.self::LISTED_PAGE.'.json');

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testAFifoInTheListFolderIsNeverOpened(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('posix_mkfifo is not available');
        }

        $sandbox = $this->listedTree();
        self::assertTrue(posix_mkfifo($sandbox->root.'/ratchet/docs/pipe.md.json', 0o600));

        $findings = $sandbox->gateResult($this->gate())->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: malformed', $findings[0]);
    }

    public function testAnUnreadableFolderInTheListFolderFailsAsUnreadable(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $sandbox = $this->listedTree();
        $sandbox->write('ratchet/docs/docs/guide/long.md.json', '{"pages": 1501}');
        chmod($sandbox->root.'/ratchet/docs/docs/guide', 0o000);

        try {
            $findings = $sandbox->gateResult($this->gate())->findings;
        } finally {
            chmod($sandbox->root.'/ratchet/docs/docs/guide', 0o700);
        }

        self::assertCount(1, $findings);
        self::assertStringStartsWith('ratchet/docs/: unreadable (', $findings[0]);
    }

    public function testARenamedPageKeepsItsListedParagraphsWhenItsFileMovesWithIt(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->git('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $this->writeList($sandbox, ['docs/architecture/renamed.md' => [$this->key($this->words(90, 'listed')) => 90]]);
        $sandbox->commitAll('docs: rename the page');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testARenamedPageWhoseMovedFileRaisesACeilingIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->git('mv', self::LISTED_PAGE, 'docs/architecture/renamed.md');
        $this->writeList($sandbox, ['docs/architecture/renamed.md' => [$this->key($this->words(90, 'listed')) => 91]]);
        $sandbox->commitAll('docs: rename the page');

        self::assertContains('ratchet/docs/docs/architecture/renamed.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it', $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testANewPageCannotTakeTheParagraphCeilingsOfAPageTheTargetBranchListsButLacks(): void
    {
        $listed = $this->words(90, 'listed');
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $this->writeList($sandbox, $this->listedParagraph());
        $sandbox->commitAll('chore: start with a stale entry');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('docs/architecture/new.md', "# New\n\n".$listed."\n");
        $this->writeList($sandbox, ['docs/architecture/new.md' => [$this->key($listed) => 90]]);
        $sandbox->commitAll('docs: add a page');

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testANewPageCannotTakeTheParagraphCeilingsOfAnUnmeasuredPageThatStays(): void
    {
        $listed = $this->words(90, 'listed');
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $sandbox->write('upstream/example.md', "# Example\n\n".$listed."\n");
        $this->writeList($sandbox, ['upstream/example.md' => [$this->key($listed) => 90]]);
        $sandbox->commitAll('chore: start with a stale entry of an unmeasured page');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('docs/architecture/new.md', "# New\n\n".$listed."\n");
        $this->writeList($sandbox, ['docs/architecture/new.md' => [$this->key($listed) => 90]]);
        $sandbox->commitAll('docs: copy the paragraph');

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testANewPageCannotTakeTheParagraphCeilingOfAReadableOldPageThatLacksItsKey(): void
    {
        $listed = $this->words(90, 'listed');
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $sandbox->write('docs/architecture/old.md', "# Old\n\nOther text.\n");
        $this->writeList($sandbox, ['docs/architecture/old.md' => [$this->key($listed) => 90]]);
        $sandbox->commitAll('chore: start with a stale entry');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        unlink($sandbox->root.'/docs/architecture/old.md');
        $sandbox->write('docs/architecture/new.md', "# New\n\n".$listed."\n");
        $this->writeList($sandbox, ['docs/architecture/new.md' => [$this->key($listed) => 90]]);
        $sandbox->commitAll('docs: replace the page');

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedGuideCannotGrowIntoAStaleCeilingAboveItsOldWords(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->page(1500)], ceilings: ['docs/guide/old.md' => 1501]);
        $sandbox->git('mv', 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->write('docs/guide/moved.md', $this->page(1500)."more\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1501]);
        $sandbox->commitAll('docs: move the guide and add a word');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPageWithoutAPageLimitHandsOnNoPageCeiling(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/architecture/old.md' => $this->page(1600)]);
        unlink($sandbox->root.'/docs/architecture/old.md');
        $sandbox->write('docs/guide/moved.md', $this->page(1600));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1600]);
        $sandbox->commitAll('docs: move the page into the guide');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testARenamedGuideThatKeepsItsTextButRaisesItsPageCountIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $sandbox->git('mv', 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->write('docs/guide/moved.md', $this->guide('old', 20)."Three more words.\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1584]);
        $sandbox->commitAll('docs: move the guide and add a line');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAnUnrelatedNewGuideCannotTakeTheSamePageCeilingOfADeletedGuide(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/other.md', $this->guide('other', 20));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/other.md' => 1581]);
        $sandbox->commitAll('docs: replace the guide');

        self::assertSame(['ratchet/docs/docs/guide/other.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAGuideListedOnlyByItsPageCeilingMovesUnchanged(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $sandbox->git('mv', 'docs/guide/old.md', 'docs/guide/moved.md');
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1581]);
        $sandbox->commitAll('docs: move the guide');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedGuideThatKeepsHalfItsParagraphsTakesItsPageCeiling(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        unlink($sandbox->root.'/docs/guide/old.md');
        // Because `>=` must be told from `>`, the page keeps exactly half of its words: 790 of 1,580.
        $sandbox->write('docs/guide/moved.md', "# Fresh\n\n".$this->paragraphs('old', 10).$this->paragraphs('new', 9).$this->words(78, 'last')."\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1580]);
        $sandbox->commitAll('docs: move and rewrite the guide');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedGuideThatKeepsLessThanHalfItsParagraphsIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/moved.md', $this->guide('old', 9).$this->paragraphs('new', 11));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1581]);
        $sandbox->commitAll('docs: move and rewrite the guide');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testACopiedGuideCannotTakeTheCeilingOfAGuideThatStays(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $sandbox->write('docs/guide/copy.md', $this->guide('old', 20));
        $sandbox->write('docs/guide/old.md', "# Old\n\nNow short.\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/copy.md' => 1581]);
        $sandbox->commitAll('docs: copy the guide and shorten the original');

        self::assertSame(['ratchet/docs/docs/guide/copy.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testTwoGuidesRenamedAtOnceEachKeepAFittingCeiling(): void
    {
        $sandbox = $this->changeWithGuidesOnMain([
            'docs/guide/a.md' => $this->guide('shared', 21),
            'docs/guide/b.md' => $this->guide('shared', 20),
        ]);
        $sandbox->git('mv', 'docs/guide/b.md', 'docs/guide/c.md');
        $sandbox->git('mv', 'docs/guide/a.md', 'docs/guide/d.md');
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/c.md' => 1581, 'docs/guide/d.md' => 1660]);
        $sandbox->commitAll('docs: rename both guides');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testRenamesThatAllFitOnlyByMovingAnEarlierPairingPass(): void
    {
        [$shared, $first, $second] = [$this->words(90, 'shared'), $this->words(81, 'first'), $this->words(95, 'second')];
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('docs/architecture/a.md', "# A\n\n".$shared."\n\n".$first."\n");
        $sandbox->write('docs/architecture/b.md', "# B\n\n".$shared."\n\n".$second."\n");
        $this->writeList($sandbox, [
            'docs/architecture/a.md' => [$this->key($shared) => 90, $this->key($first) => 81],
            'docs/architecture/b.md' => [$this->key($shared) => 90, $this->key($second) => 95],
        ]);
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        new Filesystem()->remove([$sandbox->root.'/docs/architecture/a.md', $sandbox->root.'/docs/architecture/b.md']);
        $sandbox->write('docs/architecture/c.md', "# C\n\n".$shared."\n");
        $sandbox->write('docs/architecture/d.md', "# D\n\n".$shared."\n\n".$first."\n");
        $this->writeList($sandbox, [
            'docs/architecture/c.md' => [$this->key($shared) => 90],
            'docs/architecture/d.md' => [$this->key($shared) => 90, $this->key($first) => 81],
        ]);
        $sandbox->commitAll('docs: split the pages anew');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testANewGuideKeepingOneListedParagraphCannotTakeTheDeletedGuidesPageCeiling(): void
    {
        $kept = $this->words(90, 'kept');
        $old = "# Page\n\n".$kept."\n\n".$this->paragraphs('old', 19);
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $old], ['docs/guide/old.md' => [$this->key($kept) => 90]]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/other.md', "# Page\n\n".$kept."\n\n".$this->paragraphs('other', 19));
        $this->writeList($sandbox, [...$this->listedParagraph(), 'docs/guide/other.md' => [$this->key($kept) => 90]], ['docs/guide/other.md' => 1592]);
        $sandbox->commitAll('docs: replace the guide around one paragraph');

        self::assertSame(['ratchet/docs/docs/guide/other.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAGuideTheTargetBranchHoldsCannotTakeTheCeilingOfADeletedGuideMergedIntoIt(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('docs/guide/several.md', "# Several\n\nA short page.\n");
        $sandbox->commitAll('docs: add a short guide');
        $sandbox->git('switch', '--quiet', '-C', 'change', 'main');
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/several.md', $this->guide('old', 20));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/several.md' => 1581]);
        $sandbox->commitAll('docs: merge the guide into another');

        self::assertSame(['ratchet/docs/docs/guide/several.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedGuideThatKeepsItsIntroButReplacesItsTableIsRefusedAsGrowth(): void
    {
        $intro = $this->words(21, 'intro');
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => "# Page\n\n".$intro."\n\n".$this->table('old')]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/moved.md', "# Page\n\n".$intro."\n\n".$this->table('new'));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1624]);
        $sandbox->commitAll('docs: move the guide and replace its table');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMovedGuideThatKeepsItsTableTakesItsPageCeiling(): void
    {
        $intro = $this->words(21, 'intro');
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => "# Page\n\n".$intro."\n\n".$this->table('old')]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/moved.md', "# Page\n\n".$this->words(21, 'fresh')."\n\n".$this->table('old'));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1624]);
        $sandbox->commitAll('docs: move the guide and rewrite its intro');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testOnlyOneOfTwoCopiesOfADeletedGuideTakesItsPageCeiling(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        unlink($sandbox->root.'/docs/guide/old.md');
        $sandbox->write('docs/guide/a.md', $this->guide('old', 20));
        $sandbox->write('docs/guide/b.md', $this->guide('old', 20));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/a.md' => 1581, 'docs/guide/b.md' => 1581]);
        $sandbox->commitAll('docs: copy the guide twice');

        self::assertSame(['ratchet/docs/docs/guide/b.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAnUnreadableRenamedGuideOnTheTargetBranchFails(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $blob = trim($sandbox->git('rev-parse', 'main:docs/guide/old.md')->output);
        $sandbox->git('mv', 'docs/guide/old.md', 'docs/guide/moved.md');
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1581]);
        $sandbox->commitAll('docs: move the guide');
        $sandbox->removeObject($blob);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertCount(1, $findings);
        self::assertStringStartsWith('the renamed pages on the target branch: unreadable', $findings[0]);
    }

    public function testAGuideMovedFromAnOldPageThatIsNotValidUtf8IsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeWithGuidesOnMain(['docs/guide/old.md' => $this->guide('old', 20)]);
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->write('docs/guide/old.md', $this->guide('old', 20)."\xff\n");
        $sandbox->commitAll('docs: break the guide');
        $sandbox->git('switch', '--quiet', '-C', 'change', 'main');
        $sandbox->git('mv', 'docs/guide/old.md', 'docs/guide/moved.md');
        $sandbox->write('docs/guide/moved.md', $this->guide('old', 20));
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/moved.md' => 1581]);
        $sandbox->commitAll('docs: move the guide');

        self::assertSame(['ratchet/docs/docs/guide/moved.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAListedKeyOfOnlyDigitsInTheFormerSharedFileIsRead(): void
    {
        $list = new DocsLegacyBaseFile()->listOf('{"cleanup": "#1", "paragraphs": {"docs/a.md": {"1234567890123456": 90}}, "pages": {}}');

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', '1234567890123456'));
    }

    // Because only a broken git lists the shared file in one call and not in the other, a stand-in git prints nothing for the listing without recursion.
    public function testTargetBranchListingsThatDisagreeOnTheSharedFileFail(): void
    {
        $sandbox = $this->changeOnALegacyMain();
        $this->writeList($sandbox, $this->listedParagraph());
        $sandbox->commitAll('chore: split the list');
        $tools = $sandbox->root.'-tools';
        new Filesystem()->dumpFile($tools.'/git', "#!/bin/sh\ncase \" $* \" in *' ls-tree '*) case \" $* \" in *' -r '*) ;; *) exit 0 ;; esac ;; esac\nexec ".(new ExecutableFinder()->find('git') ?? 'git')." \"\$@\"\n");
        new Filesystem()->chmod($tools.'/git', 0o755);
        $previous = (string) getenv('PATH');
        putenv('PATH='.$tools.':'.$previous);

        try {
            $findings = $sandbox->gateResult($this->gate(), 'main')->findings;
        } finally {
            putenv('PATH='.$previous);
            new Filesystem()->remove($tools);
        }

        self::assertSame(['ratchet/docs/ on the target branch: unreadable, so the change cannot be compared with it (ratchet/docs.json: the two listings of the target branch disagree); fetch the target branch again'], $findings);
    }

    public function testSplittingATargetBranchListThatIsStillTheSharedFileWithTheSameEntriesPasses(): void
    {
        $sandbox = $this->changeOnALegacyMain(['docs/guide/long.md' => 1501]);
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/long.md' => 1501]);
        $sandbox->commitAll('chore: split the list');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testASplitThatAddsAKeyAgainstATargetBranchSharedFileFails(): void
    {
        $sandbox = $this->changeOnALegacyMain();
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n\n".$this->words(85, 'more')."\n");
        $this->writeList($sandbox, [self::LISTED_PAGE => [$this->key($this->words(90, 'listed')) => 90, $this->key($this->words(85, 'more')) => 85]]);
        $sandbox->commitAll('chore: split the list and add a paragraph');

        self::assertSame(['ratchet/docs/'.self::LISTED_PAGE.'.json: paragraph '.$this->key($this->words(85, 'more')).' of '.self::LISTED_PAGE.' is not on the target branch\'s list; the list may only shrink, so bring the paragraph within 80 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testASplitThatRaisesAPageCeilingAgainstATargetBranchSharedFileFails(): void
    {
        $sandbox = $this->changeOnALegacyMain(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1501)."\nMore.\n");
        $this->writeList($sandbox, $this->listedParagraph(), ['docs/guide/long.md' => 1502]);
        $sandbox->commitAll('chore: split the list and grow the page');

        self::assertSame(['ratchet/docs/docs/guide/long.md.json: page docs/guide/long.md rose from 1501 to 1502 words; the list may only shrink, so cut the page to at most 1501 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testASplitAgainstAMalformedTargetBranchSharedFileFails(): void
    {
        $sandbox = $this->changeFromATargetBranchWhoseListPathIs('ratchet/docs.json', static function (Sandbox $sandbox): void {
            $sandbox->write('ratchet/docs.json', '{"cleanup": "#1", "paragraphs": {"docs/a.md": {}}, "pages": {}}');
        });

        self::assertSame(['ratchet/docs.json on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAFolderInPlaceOfTheSharedFileOnTheTargetBranchFailsAsMalformed(): void
    {
        $sandbox = $this->changeFromATargetBranchWhoseListPathIs('ratchet/docs.json', static function (Sandbox $sandbox): void {
            $sandbox->write('ratchet/docs.json/cleanup.json', '{"cleanup": "#1"}');
        });

        self::assertSame(['ratchet/docs.json on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    #[DataProvider('emptyFoldersOnTheTargetBranch')]
    public function testAnEmptyFolderInPlaceOfAListOnTheTargetBranchFailsAsMalformed(string $name, string $location): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $setup = $sandbox->runScript(str_replace('NAME', $name, <<<'SH'
            set -eu
            empty=$(git mktree </dev/null)
            ratchet=$(printf '040000 tree %s\tNAME\n' "$empty" | git mktree)
            root=$(printf '040000 tree %s\tratchet\n' "$ratchet" | git mktree)
            commit=$(git -c user.name=Gate -c user.email=gate@example.test commit-tree "$root" -m 'chore: start with an empty folder')
            git update-ref refs/heads/main "$commit"
            SH));
        self::assertTrue($setup->succeeded(), $setup->output);
        $sandbox->git('switch', '--quiet', '--create', 'change', 'main');
        $paragraph = $this->words(81, 'fresh');
        $sandbox->write('README.md', $paragraph."\n");
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');
        $sandbox->write('ratchet/docs/README.md.json', '{"paragraphs": {"'.$this->key($paragraph).'": 81}}');
        $sandbox->commitAll('docs: list a new exception');

        self::assertSame([$location.' on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptyFoldersOnTheTargetBranch(): array
    {
        return ['the shared file' => ['docs.json', 'ratchet/docs.json'], 'the list folder' => ['docs', 'ratchet/docs/']];
    }

    public function testAnInvalidFormerSharedListFileIsNeverRead(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('ratchet/docs.json', '{}');

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageFileWithNoEntriesLeftFailsAskingToDeleteIt(): void
    {
        $sandbox = $this->listedTree();
        $sandbox->write('ratchet/docs/README.md.json', '{"paragraphs": {}}');

        self::assertSame(['ratchet/docs/README.md.json: no entries left; delete the file'], $sandbox->gateResult($this->gate())->findings);
    }

    public function testAPageFileWithOnlyAPageCeilingIsNotEmpty(): void
    {
        $sandbox = $this->listedTree(['docs/guide/long.md' => 1501]);
        $sandbox->write('docs/guide/long.md', $this->page(1501));

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testTwoBranchesThatEachRemoveAKeyOfADifferentPageMergeWithoutConflict(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('docs/architecture/one.md', "# One\n\n".$this->words(90, 'one')."\n\n".$this->words(91, 'uno')."\n");
        $sandbox->write('docs/architecture/two.md', "# Two\n\n".$this->words(90, 'two')."\n\n".$this->words(91, 'dos')."\n");
        $this->writeList($sandbox, [
            'docs/architecture/one.md' => [$this->key($this->words(90, 'one')) => 90, $this->key($this->words(91, 'uno')) => 91],
            'docs/architecture/two.md' => [$this->key($this->words(90, 'two')) => 90, $this->key($this->words(91, 'dos')) => 91],
        ]);
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'first');
        $sandbox->write('docs/architecture/one.md', "# One\n\n".$this->words(90, 'one')."\n");
        $this->writeList($sandbox, [
            'docs/architecture/one.md' => [$this->key($this->words(90, 'one')) => 90],
            'docs/architecture/two.md' => [$this->key($this->words(90, 'two')) => 90, $this->key($this->words(91, 'dos')) => 91],
        ]);
        $sandbox->commitAll('docs: shorten the first page');
        $sandbox->git('switch', '--quiet', 'main');
        $sandbox->git('switch', '--quiet', '--create', 'second');
        $sandbox->write('docs/architecture/two.md', "# Two\n\n".$this->words(90, 'two')."\n");
        $this->writeList($sandbox, [
            'docs/architecture/one.md' => [$this->key($this->words(90, 'one')) => 90, $this->key($this->words(91, 'uno')) => 91],
            'docs/architecture/two.md' => [$this->key($this->words(90, 'two')) => 90],
        ]);
        $sandbox->commitAll('docs: shorten the second page');

        $merged = $sandbox->git('merge', '--no-edit', 'first');

        self::assertTrue($merged->succeeded(), $merged->output);
        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testATargetBranchSplitWithoutItsCleanupFileFailsAsMalformed(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('ratchet/docs/docs/a.md.json', '{"paragraphs": {}}');
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $this->writeListedTree($sandbox);
        $sandbox->commitAll('feat: add the gate');

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testALinkedCleanupFileOnTheTargetBranchFailsAsMalformed(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        new Filesystem()->mkdir($sandbox->root.'/ratchet/docs');
        $sandbox->symlink('ratchet/docs/cleanup.json', '{"cleanup":"#1"}');
        $sandbox->commitAll('chore: start with a linked cleanup file');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        new Filesystem()->remove($sandbox->root.'/ratchet/docs/cleanup.json');
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');
        $sandbox->commitAll('chore: replace the link with a file');

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAnUnreadableFormerSharedListFileOnTheTargetBranchIsIgnored(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');
        $sandbox->write('ratchet/docs.json', '{"cleanup": "#1", "paragraphs": {"docs/a.md": {}}, "pages": {}}');
        $sandbox->commitAll('chore: start with both layouts');
        $blob = trim($sandbox->git('rev-parse', 'main:ratchet/docs.json')->output);
        $sandbox->git('switch', '--quiet', '--create', 'change');
        new Filesystem()->remove([$sandbox->root.'/ratchet/docs.json', $sandbox->root.'/.git/objects/'.substr($blob, 0, 2).'/'.substr($blob, 2)]);
        $sandbox->commitAll('chore: remove the leftover legacy file');

        self::assertSame([], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testALinkedListFolderOnTheTargetBranchFailsAsMalformed(): void
    {
        $sandbox = $this->changeFromATargetBranchWhoseListPathIs('ratchet/docs', static function (Sandbox $sandbox): void {
            new Filesystem()->mkdir($sandbox->root.'/ratchet');
            $sandbox->symlink('ratchet/docs', 'placeholder');
        });

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAPlainFileInPlaceOfTheListFolderOnTheTargetBranchFailsAsMalformed(): void
    {
        $sandbox = $this->changeFromATargetBranchWhoseListPathIs('ratchet/docs', static function (Sandbox $sandbox): void {
            $sandbox->write('ratchet/docs', 'placeholder');
        });

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testALinkedRatchetFolderOnTheTargetBranchFailsAsMalformed(): void
    {
        $sandbox = $this->changeFromATargetBranchWhoseListPathIs('ratchet', static function (Sandbox $sandbox): void {
            $sandbox->symlink('ratchet', 'placeholder');
        });

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAnUnreadableFormerSharedListFileIsNeverOpened(): void
    {
        $sandbox = $this->listedTree();
        $this->skipWhenPermissionsAreIgnored();
        $sandbox->write('ratchet/docs.json', '{');
        chmod($sandbox->root.'/ratchet/docs.json', 0o000);

        self::assertSame([], $sandbox->gateResult($this->gate())->findings);
    }

    public function testADeletedPageListedOnlyByItsPageCountIsReportedOnce(): void
    {
        $sandbox = $this->changeOnAMainWithoutTheGate([], ['docs/guide/gone.md' => 1600]);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertSame(['ratchet/docs/docs/guide/gone.md.json: page docs/guide/gone.md no longer exists; remove its entry'], $findings);
    }

    public function testAPageFileTheTargetBranchLacksIsRefusedAsGrowth(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write('docs/architecture/new.md', $this->words(81, 'fresh')."\n");
        $this->writeList($sandbox, [...$this->listedParagraph(), 'docs/architecture/new.md' => [$this->key($this->words(81, 'fresh')) => 81]]);
        $sandbox->commitAll('docs: add a page');

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testANewKeyInAFileTheTargetBranchHasIsRefusedNamingThatFile(): void
    {
        $sandbox = $this->changeOnAMainWithTheGate();
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n\n".$this->words(85, 'more')."\n");
        $this->writeList($sandbox, [self::LISTED_PAGE => [$this->key($this->words(90, 'listed')) => 90, $this->key($this->words(85, 'more')) => 85]]);
        $sandbox->commitAll('docs: add a paragraph');

        self::assertSame(['ratchet/docs/'.self::LISTED_PAGE.'.json: paragraph '.$this->key($this->words(85, 'more')).' of '.self::LISTED_PAGE.' is not on the target branch\'s list; the list may only shrink, so bring the paragraph within 80 words instead'], $sandbox->gateResult($this->gate(), 'main')->findings);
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
        self::assertStringStartsWith('ratchet/docs/ on the target branch: unreadable', $findings[0]);
    }

    public function testAStaleKeyFailsWhileTheTargetBranchHasNoGate(): void
    {
        $sandbox = $this->changeOnAMainWithoutTheGate(['docs/architecture/gone.md' => ['00000000000000aa' => 90]]);

        $findings = $sandbox->gateResult($this->gate(), 'main')->findings;

        self::assertSame(['ratchet/docs/docs/architecture/gone.md.json: page docs/architecture/gone.md no longer exists; remove its entry'], $findings);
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

        self::assertSame(['ratchet/docs/docs/architecture/new.md.json is not on the target branch\'s list; the list may only shrink, so bring the page within the limits instead of listing it'], $sandbox->gateResult($this->gate(), 'main')->findings);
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
        $this->writeList($sandbox, $this->listedParagraph());
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#2"}');
        $sandbox->commitAll('chore: swap the cleanup issue');

        self::assertSame(['ratchet/docs/cleanup.json: the cleanup issue changed from #1 to #2; the list may only shrink, so keep #1'], $sandbox->gateResult($this->gate(), 'main')->findings);
    }

    public function testAMalformedListOnTheTargetBranchFails(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');
        $sandbox->write('ratchet/docs/1.json', '{"pages": 100}');
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $this->writeListedTree($sandbox);
        $sandbox->commitAll('feat: add the gate');

        self::assertSame(['ratchet/docs/ on the target branch: malformed, so the change cannot be compared with it; fix the list on the target branch first'], $sandbox->gateResult($this->gate(), 'main')->findings);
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
        return new DocsGate(new MarkdownReader(new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents())));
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

    // Because every paragraph holds its own numbered word, each has a key of its own, while a guide of the same word shares them.
    private function guide(string $word, int $paragraphs): string
    {
        return "# Page\n\n".$this->paragraphs($word, $paragraphs);
    }

    private function paragraphs(string $word, int $count): string
    {
        return implode('', array_map(fn (int $index): string => $this->words(79, $word.$index)."\n\n", range(0, $count - 1)));
    }

    // Because a table counts toward the page but holds no paragraph, its 20 rows of 80 words each carry most of the page.
    private function table(string $word): string
    {
        return "| Term | Meaning |\n|---|---|\n".implode('', array_map(fn (int $index): string => '| '.$word.$index.' | '.$this->words(79, $word.$index)." |\n", range(0, 19)));
    }

    // Because each guide is listed by its page count alone, only the text of the pages can show which guide moved where.
    /**
     * @param array<string, string>             $guides
     * @param array<string, array<string, int>> $paragraphs
     * @param array<string, int>                $ceilings
     */
    private function changeWithGuidesOnMain(array $guides, array $paragraphs = [], array $ceilings = []): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        foreach ($guides as $path => $text) {
            $sandbox->write($path, $text);
            $ceilings[$path] ??= (int) preg_match_all('/\S*[\p{L}\p{N}]\S*/u', $text);
        }

        $this->writeList($sandbox, [...$this->listedParagraph(), ...$paragraphs], $ceilings);
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');

        return $sandbox;
    }

    /**
     * @param array<string, int> $pages
     */
    private function changeOnALegacyMain(array $pages = []): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n\nA short readme.\n");
        $sandbox->write(self::LISTED_PAGE, "# Long\n\n".$this->words(90, 'listed')."\n");
        $sandbox->write('ratchet/docs.json', json_encode(['cleanup' => '#1', 'paragraphs' => (object) $this->listedParagraph(), 'pages' => (object) $pages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        foreach (array_keys($pages) as $page) {
            $sandbox->write($page, $this->page(1501));
        }

        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        new Filesystem()->remove($sandbox->root.'/ratchet/docs.json');

        return $sandbox;
    }

    /**
     * @param callable(Sandbox): void $placeOnTheTargetBranch
     */
    private function changeFromATargetBranchWhoseListPathIs(string $path, callable $placeOnTheTargetBranch): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "# Shop\n");
        $placeOnTheTargetBranch($sandbox);
        $sandbox->commitAll('chore: start with an odd list path');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        new Filesystem()->remove($sandbox->root.'/'.$path);
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');
        $sandbox->commitAll('chore: replace it with a split list');

        return $sandbox;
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
    private function writeList(Sandbox $sandbox, array $paragraphs, array $pages = []): void
    {
        new Filesystem()->remove($sandbox->root.'/ratchet/docs');
        $sandbox->write('ratchet/docs/cleanup.json', '{"cleanup": "#1"}');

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

    private function key(string $text): string
    {
        return new MarkdownParagraph($text, 0, 1)->key();
    }

    private function words(int $count, string $word): string
    {
        return implode(' ', array_fill(0, $count, $word));
    }

    // Because only the page limit is under test, the words go into paragraphs that each stay within the paragraph limit.
    private function page(int $words): string
    {
        $paragraphs = array_map(static fn (array $chunk): string => implode(' ', $chunk), array_chunk(array_fill(0, $words - 1, 'step'), 79));

        return "# Page\n\n".implode("\n\n", $paragraphs)."\n";
    }
}
