<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GateResult;
use Intakt\Gates\GitignoreCheckout;
use Intakt\Gates\IgnoredFilesGate;
use Intakt\Gates\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(IgnoredFilesGate::class)]
#[CoversClass(GitignoreCheckout::class)]
#[UsesClass(Workspace::class)]
#[UsesClass(GateResult::class)]
final class IgnoredFilesGateTest extends SandboxTestCase
{
    public function testAForceAddedIgnoredFileFailsTheGateWithItsPath(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('var/debug.log', "trace\n");
        $sandbox->git('add', '--force', 'var/debug.log');

        $run = $sandbox->check('--only=ignored');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertTrue($run->failed('ignored'), $run->output());
        self::assertStringContainsString('var/debug.log: tracked, but .gitignore excludes it', $run->findingsOf('ignored'));
    }

    public function testARepositoryWithNothingIgnoredTrackedPasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('var/debug.log', "trace\n");
        $sandbox->write('src/Report.php', "<?php\n");
        $sandbox->commitAll('feat: add the report');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testAnIgnoredFileInANestedGitignoreFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('docs/.gitignore', "draft.md\n");
        $sandbox->write('docs/draft.md', "# Draft\n");
        $sandbox->git('add', '--force', 'docs');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->failed('ignored'), $run->output());
        self::assertStringContainsString('docs/draft.md', $run->findingsOf('ignored'));
    }

    public function testAFileExcludedOnlyByInfoExcludePasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.git/info/exclude', "notes.txt\n");
        $sandbox->write('notes.txt', "mine\n");
        $sandbox->git('add', '--force', 'notes.txt');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testAFileExcludedOnlyByARepositoryLocalExcludesFilePasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.git/local-excludes', "notes.txt\n");
        $sandbox->git('config', 'core.excludesFile', '.git/local-excludes');
        $sandbox->write('notes.txt', "mine\n");
        $sandbox->git('add', '--force', 'notes.txt');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testAnIgnoredFileTrackedInAnEarlierCommitFailsWhenTheLatestCommitChangesAnotherFile(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('var/debug.log', "trace\n");
        $sandbox->git('add', '--force', 'var/debug.log');
        $sandbox->git('commit', '--quiet', '--message', 'chore: keep the log');
        $sandbox->git('switch', '--quiet', '--create', 'feature');
        $sandbox->write('README.md', "# Readme\n");
        $sandbox->commitAll('docs: add the readme');

        $run = $sandbox->runGate(new IgnoredFilesGate(), 'main');

        self::assertTrue($run->failed('ignored'), $run->output());
        self::assertStringContainsString('var/debug.log', $run->findingsOf('ignored'));
    }

    public function testANegatedRuleInGitignoreLetsATrackedFilePass(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n!/var/kept.log\n");
        $sandbox->write('var/kept.log', "kept\n");
        $sandbox->commitAll('chore: keep one log');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testANegatedRuleUnderAnExcludedDirectoryStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("/out/\n!/out/a.txt\n");
        $sandbox->write('out/a.txt', "kept\n");
        $sandbox->git('add', '--force', 'out/a.txt');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->failed('ignored'), $run->output());
        self::assertStringContainsString('out/a.txt', $run->findingsOf('ignored'));
    }

    public function testANegatedRuleUnderADirectoryContentsRuleLetsATrackedFilePass(): void
    {
        $sandbox = $this->repositoryIgnoring("/out/*\n!/out/a.txt\n");
        $sandbox->write('out/a.txt', "kept\n");
        $sandbox->commitAll('chore: keep one output');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testANegatedRuleWithUnescapedBracketsReIncludesTheGlobMatchAndLeavesTheLiteralNameFailing(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n!build[1].tmp\n");
        $sandbox->write('build[1].tmp', "data\n");
        $sandbox->write('build1.tmp', "data\n");
        $sandbox->git('add', '--force', '--', 'build[1].tmp', 'build1.tmp');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(['build[1].tmp: tracked, but .gitignore excludes it'], $result->findings);
    }

    public function testANegatedRuleWithEscapedBracketsReIncludesOnlyTheLiteralName(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n!/build\\[1\\].tmp\n");
        $sandbox->write('build[1].tmp', "data\n");
        $sandbox->write('build1.tmp', "data\n");
        $sandbox->git('add', '--force', '--', 'build[1].tmp', 'build1.tmp');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(['build1.tmp: tracked, but .gitignore excludes it'], $result->findings);
    }

    public function testTheDocumentedUntrackCommandWithAShellQuotedGlobNameUntracksOnlyThatFile(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n!build1.tmp\n");
        $sandbox->write('build[1].tmp', "data\n");
        $sandbox->write('build1.tmp', "data\n");
        $sandbox->git('add', '--force', '--', 'build[1].tmp', 'build1.tmp');

        $sandbox->runScript("git --literal-pathspecs rm --cached -- 'build[1].tmp'");

        self::assertSame("build1.tmp\n", $sandbox->git('ls-files', '--', '*.tmp')->output);
    }

    public function testTheDocumentedUntrackCommandWithAnApostropheWrittenAsQuoteBackslashQuoteQuoteUntracksOnlyThatFile(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n!ab.tmp\n");
        $sandbox->write("a''b.tmp", "data\n");
        $sandbox->write('ab.tmp', "data\n");
        $sandbox->git('add', '--force', '--', "a''b.tmp", 'ab.tmp');

        $sandbox->runScript("git --literal-pathspecs rm --cached -- '".str_replace("'", "'\\''", "a''b.tmp")."'");

        self::assertSame("ab.tmp\n", $sandbox->git('ls-files', '--', '*.tmp')->output);
    }

    public function testAQuotedPathTypedBetweenDollarQuotesUntracksTheFileItNames(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("report-\xFF.tmp", "data\n");
        $sandbox->git('add', '--force', "report-\xFF.tmp");
        $quoted = strstr($this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()))[0], ': tracked', true);

        $sandbox->runScript("git --literal-pathspecs rm --cached -- $'".substr((string) $quoted, 1, -1)."'");

        self::assertTrue($sandbox->runGate(new IgnoredFilesGate())->passed('ignored'));
    }

    public function testAPathWithThreeIndexStagesGivesExactlyOneFinding(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('blob.txt', "conflict\n");
        $blob = trim($sandbox->git('hash-object', '-w', 'blob.txt')->output);
        $entries = implode('', array_map(static fn (int $stage): string => '100644 '.$blob.' '.$stage."\tbuild.log\n", [1, 2, 3]));
        $sandbox->runScript('printf %s "$ENTRIES" | git update-index --index-info', ['ENTRIES' => $entries]);

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(['build.log: tracked, but .gitignore excludes it'], $result->findings);
    }

    public function testAPathWithByteFfIsQuotedWithOctalInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("report-\xFF.tmp", "data\n");
        $sandbox->git('add', '--force', "report-\xFF.tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"report-\377.tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathWithANewlineIsQuotedWithCEscapesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("notes\n\"draft\".tmp", "data\n");
        $sandbox->git('add', '--force', "notes\n\"draft\".tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"notes\n\"draft\".tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathEndingInANewlineIsQuotedWithCEscapesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("report*\n");
        $sandbox->write("report.tmp\n", "data\n");
        $sandbox->git('add', '--force', "report.tmp\n");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"report.tmp\n": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathWithARightToLeftOverrideIsQuotedWithOctalBytesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("one\u{202E}owt.tmp", "data\n");
        $sandbox->git('add', '--force', "one\u{202E}owt.tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"one\342\200\256owt.tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathWithAUnicodeNextLineIsQuotedWithOctalBytesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("one\u{0085}two.tmp", "data\n");
        $sandbox->git('add', '--force', "one\u{0085}two.tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"one\302\205two.tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathWithAUnicodeLineSeparatorIsQuotedWithOctalBytesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("one\u{2028}two.tmp", "data\n");
        $sandbox->git('add', '--force', "one\u{2028}two.tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"one\342\200\250two.tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathWithATabAndABellIsQuotedWithCEscapesInTheFullReport(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write("a\tb\x07\\c.tmp", "data\n");
        $sandbox->git('add', '--force', "a\tb\x07\\c.tmp");

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"a\tb\a\\\\c.tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathInValidUtf8WithoutControlCharactersStaysAsItIs(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write('café "menu".tmp', "data\n");
        $sandbox->git('add', '--force', 'café "menu".tmp');

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['café "menu".tmp: tracked, but .gitignore excludes it'], $findings);
    }

    public function testAPathThatStartsWithADoubleQuoteIsQuotedSoItCannotPassForAQuotedOne(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write('"a\n".tmp', "data\n");
        $sandbox->git('add', '--force', '"a\n".tmp');

        $findings = $this->fullFindingsOf($sandbox->gateResult(new IgnoredFilesGate()));

        self::assertSame(['"\"a\\\\n\".tmp": tracked, but .gitignore excludes it'], $findings);
    }

    public function testAnUnreadableIndexFailsTheGateWithGitsError(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.git/index', 'not an index');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->failed('ignored'), $run->output());
        self::assertStringContainsString('git ls-files failed', $run->findingsOf('ignored'));
    }

    public function testATreeWithoutGitPassesWithANote(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('notes.txt', "plain\n");

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
        self::assertStringContainsString('no git index', $run->noteOf('ignored'));
    }

    public function testEmptyingTheCommittedGitignoreWithoutStagingFailsTheGateForThatRuleFile(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('var/debug.log', "trace\n");
        $sandbox->git('add', '--force', 'var/debug.log');
        $sandbox->git('commit', '--quiet', '--message', 'chore: keep the log');
        $sandbox->write('.gitignore', '');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testDeletingATrackedNestedGitignoreFromTheWorkingTreeFailsTheGateWithItsPath(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('docs/.gitignore', "draft.md\n");
        $sandbox->commitAll('docs: ignore drafts');
        unlink($sandbox->root.'/docs/.gitignore');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('docs/.gitignore')], $result->findings);
    }

    public function testAStagedRuleEditWithNothingIgnoredTrackedPasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.gitignore', "*.log\n*.tmp\n");
        $sandbox->git('add', '.gitignore');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testARuleEditKeepingSizeAndModificationTimeFailsTheGateWhenGitDoesNotTrustCtime(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->git('config', 'core.trustctime', 'false');
        $sandbox->write('.gitignore', "*.log\n");
        $stamp = 1_700_000_000;
        touch($sandbox->root.'/.gitignore', $stamp);
        $sandbox->commitAll('chore: ignore logs');
        $sandbox->write('.gitignore', "*.tmp\n");
        touch($sandbox->root.'/.gitignore', $stamp);

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('diff', '--name-only')->output, 'git diff trusts the stat data in this scenario');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testATrackedGitignoreReplacedByASymlinkInTheWorkingTreeFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('rules.txt', "*.log\n");
        unlink($sandbox->root.'/.gitignore');
        $sandbox->symlink('.gitignore', 'rules.txt');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnUntrackedSymlinkedGitignoreBesideATrackedFilePasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('rules.txt', "*.txt\n");
        $sandbox->write('logs/keep.txt', "kept\n");
        $sandbox->commitAll('chore: keep the logs folder');
        $sandbox->symlink('logs/.gitignore', '../rules.txt');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testATrackedSymlinkedGitignoreThatIsUnchangedPasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('rules.txt', "*.txt\n");
        $sandbox->write('logs/keep.txt', "kept\n");
        $sandbox->symlink('logs/.gitignore', '../rules.txt');
        $sandbox->commitAll('chore: link the logs rules');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testAnUnchangedGitignoreInAFolderNamedLikeAnOptionPasses(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('-rules/.gitignore', "draft.md\n");
        $sandbox->commitAll('chore: ignore drafts');

        $run = $sandbox->runGate(new IgnoredFilesGate());

        self::assertTrue($run->passed('ignored'), $run->output());
    }

    public function testAConflictedGitignoreGivesNoDifferingRuleFinding(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $blob = trim($sandbox->git('hash-object', '-w', '.gitignore')->output);
        $entries = '0 '.str_repeat('0', strlen($blob))."\t.gitignore\n".implode('', array_map(static fn (int $stage): string => '100644 '.$blob.' '.$stage."\t.gitignore\n", [1, 2, 3]));
        $sandbox->runScript('printf %s "$ENTRIES" | git update-index --index-info', ['ENTRIES' => $entries]);

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testAGitignoreCheckedOutWithCrlfLineEndingsByTheCommittedAttributesPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesWithCrlf();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertStringContainsString("\r\n", (string) file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditInACrlfCheckedOutGitignoreStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesWithCrlf();
        $sandbox->write('sub dir/.gitignore', "*.bak\r\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('sub dir/.gitignore')], $result->findings);
    }

    public function testAGitignoreWhoseIdentKeywordTheCommittedAttributesExpandedPasses(): void
    {
        $sandbox = $this->repositoryExpandingTheIdentKeywordInTheRules();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertStringContainsString('$Id: ', (string) file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditBesideAnExpandedIdentKeywordStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryExpandingTheIdentKeywordInTheRules();
        $expanded = (string) file_get_contents($sandbox->root.'/.gitignore');
        $sandbox->write('.gitignore', str_replace('*.log', '*.bak', $expanded));

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnUnstagedEditFromAnIdentKeywordToAFreeFormIdStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("# \$Id\$\n*.log\n");
        $sandbox->write('.gitignore', "# \$Id: x \$\n*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAPatternEditFromLogToBakBesideAnObjectIdShapedIdKeywordWithoutTheIdentAttributeStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("# \$Id\$\n*.log\n");
        $sandbox->write('.gitignore', '# $Id: '.str_repeat('a', 40)." \$\n*.bak\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnObjectIdShapedIdKeywordReplacingALiteralRuleInALatin1GitignoreWithoutTheIdentAttributeFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=ISO-8859-1\n");
        $sandbox->write('.gitignore', "# caf\xE9\n\$Id\$\n");
        $sandbox->commitAll('chore: commit encoded rules');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');
        $sandbox->write('.gitignore', "# caf\xE9\n\$Id: ".str_repeat('a', 40)." \$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(1, $sandbox->git('check-ignore', '--', '$Id$')->exitCode, 'git no longer excludes the literal name');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIdentKeywordExpandedInALatin1GitignorePasses(): void
    {
        $sandbox = $this->repositoryExpandingTheIdentKeywordInLatin1Rules();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertStringStartsWith("# caf\xE9 \$Id: ", (string) file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testADollarSignBesideThePlainIdKeywordInAPlainGitignoreUnderTheIdentAttributeCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryKeepingADoubledDollarIdKeywordUnder(".gitignore ident\n", "# \$\$Id\$\n*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAPlainGitignoreWithoutAnIdKeywordUnderTheIdentAttributePasses(): void
    {
        $sandbox = $this->repositoryKeepingADoubledDollarIdKeywordUnder(".gitignore ident\n", "*.log\nprice\$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testADollarSignBesideThePlainIdKeywordInAnEncodedGitignoreUnderTheIdentAttributeCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryKeepingADoubledDollarIdKeywordUnder(".gitignore text ident working-tree-encoding=ISO-8859-1\n", "# caf\xC3\xA9 \$\$Id\$\n*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnExpandedIdentKeywordRewrittenToAnotherObjectIdInALatin1GitignoreFailsTheGate(): void
    {
        $sandbox = $this->repositoryExpandingTheIdentKeywordInLatin1Rules();
        $sandbox->write('.gitignore', "# caf\xE9 \$Id: ".str_repeat('a', 40)." \$\n*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAGitignoreCheckedOutInTheEncodingTheCommittedAttributesNamePasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInLatin1();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("caf\xE9.log\n", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditInAnEncodedGitignoreStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInLatin1();
        $sandbox->write('.gitignore', "caf\xE9.bak\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnEncodedGitignoreWhoseCharsetPhpCannotDecodeCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInLatin1();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=NO-SUCH-CHARSET\n");
        $sandbox->git('add', '.gitattributes');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnEditFromAWildcardToAByteInvalidInTheNamedCharsetStillFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=SHIFT_JIS\n");
        $sandbox->write('.gitignore', "a?.log\n");
        $sandbox->commitAll('chore: check out the rules in shift_jis');
        $sandbox->write('.gitignore', "a\x80.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAGitignoreCheckedOutInCp437ByTheCommittedAttributesPasses(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=CP437\n");
        $sandbox->write('.gitignore', "caf\x82.log\n");
        $sandbox->commitAll('chore: check out the rules in cp437');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("caf\x82.log\n", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testCopyingTheStagedUtf8BlobOverLatin1RulesFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInLatin1();
        $sandbox->write('.gitignore', $sandbox->git('show', 'HEAD:.gitignore')->output);

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAGitignoreCheckedOutInUtf16LittleEndianWithByteOrderMarkPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInUtf16LeBom();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\xFF\xFE*\0.\0l\0o\0g\0\n\0", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditInAUtf16LittleEndianWithByteOrderMarkGitignoreStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInUtf16LeBom();
        $sandbox->write('.gitignore', "\xFF\xFE*\0.\0b\0a\0k\0\n\0");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAUtf16LittleEndianGitignoreMissingTheByteOrderMarkCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInUtf16LeBom();
        $sandbox->write('.gitignore', "*\0.\0l\0o\0g\0\n\0");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertContains($this->differsFromIndex('.gitignore'), $result->findings);
    }

    public function testAGitignoreWithANonUtf8ByteUnderTheUtf8WorkingTreeEncodingGitTreatsAsIdentityPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('UTF-8', "a\x80.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("a\x80.log\n", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAGitignoreUnderTheUtf8WorkingTreeEncodingSpelledWithoutCaseOrDashPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('utf8', "a\x80.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditUnderTheUtf8WorkingTreeEncodingStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('UTF-8', "a\x80.log\n");
        $sandbox->write('.gitignore', "a\x80.bak\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testACleanIbm037CheckoutOfRulesWithoutALineBreakReportsTheTrackedPathTheyExclude(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInIbm037ThatExcludeATrackedPath();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\x81\x25", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame(['"\\201%": tracked, but .gitignore excludes it'], $this->fullFindingsOf($result));
    }

    public function testACarriageReturnInsertedBeforeTheIbm037LineFeedOfAGitignoreFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInIbm037ThatExcludeATrackedPath();
        $sandbox->write('.gitignore', "\x81\x0D\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testACleanIbm037CheckoutUnderEolCrlfReportsOnlyTheTrackedPathItsCarriageReturnRuleExcludes(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesWithCrlfThatExcludeATrackedPath();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\x81\x0D\x25", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame(['"\\201\\r%": tracked, but .gitignore excludes it'], $this->fullFindingsOf($result));
    }

    public function testRemovingTheCarriageReturnThatEolCrlfWritesBeforeAnIbm037LineFeedFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesWithCrlfThatExcludeATrackedPath();
        $sandbox->write('.gitignore', "\x81\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', "\x81\x0D\x25")->exitCode, 'git no longer excludes the tracked path');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testALatin1GitignoreCheckedOutUnderTextAutoWithEolCrlfPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutLatin1RulesUnder(".gitignore text=auto eol=crlf working-tree-encoding=ISO-8859-1\n", "caf\xE9.log\r\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditInALatin1GitignoreUnderTextAutoWithEolCrlfStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutLatin1RulesUnder(".gitignore text=auto eol=crlf working-tree-encoding=ISO-8859-1\n", "caf\xE9.log\r\n");
        $sandbox->write('.gitignore', "caf\xE9.bak\r\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIbm037GitignoreUnderTextAutoWithEolCrlfCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesThatExcludeATrackedPathUnder('text=auto eol=crlf', "\x81\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertContains($this->differsFromIndex('.gitignore'), $result->findings);
    }

    public function testAddingTheShiftResetThatGitDoesNotWriteAfterAnIso2022JpRuleFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "\u{3042}");
        $sandbox->commitAll('chore: commit a rule without a line end');
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=ISO-2022-JP\n");
        $sandbox->git('add', '.gitattributes');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');
        $checkedOut = (string) file_get_contents($sandbox->root.'/.gitignore');
        $sandbox->write($checkedOut, "tracked\n");
        $sandbox->git('add', '--force', '--', $checkedOut);
        $sandbox->write('.gitignore', $checkedOut."\e(B");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\e\$B\$\"", $checkedOut);
        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', $checkedOut)->exitCode, 'git no longer excludes the tracked path');
        self::assertContains($this->differsFromIndex('.gitignore'), $result->findings);
    }

    public function testAnIso2022JpGitignoreOfAsciiRulesCheckedOutByTheCommittedAttributesPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('ISO-2022-JP', "*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testAddingTheBufferedLastCharacterGitDoesNotWriteUnderBig5HkscsFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "foo\u{00CA}");
        $sandbox->commitAll('chore: commit a rule without a line end');
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=BIG5-HKSCS\n");
        $sandbox->write('foo', "tracked\n");
        $sandbox->git('add', '--force', '--', '.gitattributes', 'foo');
        $sandbox->git('commit', '--quiet', '--message', 'chore: track the path the checked-out rule excludes');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');
        $checkedOut = (string) file_get_contents($sandbox->root.'/.gitignore');
        $excludedByCheckout = $sandbox->git('check-ignore', '--no-index', '--', 'foo')->exitCode;
        $sandbox->write('.gitignore', "foo\x88\x66");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('foo', $checkedOut, 'git writes no buffered last character');
        self::assertSame(0, $excludedByCheckout, 'the clean checkout excludes the tracked path');
        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', 'foo')->exitCode, 'the edited rules no longer exclude it');
        self::assertContains($this->differsFromIndex('.gitignore'), $result->findings);
    }

    public function testABig5HkscsGitignoreWhoseLastCharacterIsFollowedByALineEndPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('BIG5-HKSCS', "foo\x88\x66\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("foo\x88\x66\n", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame([], $result->findings);
    }

    public function testAWorkingTreeEncodingThatIsTheStringSetCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.gitattributes', ".gitignore working-tree-encoding=set\n");
        $sandbox->git('add', '.gitattributes');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIdentEqualsSetInAnAttributesCommentLeavesACleanLatin1IdentCheckoutPassing(): void
    {
        $sandbox = $this->repositoryCheckingOutLatin1RulesUnder("# The `ident=set` spelling is a string.\n.gitignore ident text working-tree-encoding=ISO-8859-1\n", "# caf\xE9 \$Id\$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAnIdentEqualsSetInACommentAfterAByteOrderMarkLeavesACleanLatin1IdentCheckoutPassing(): void
    {
        $sandbox = $this->repositoryCheckingOutLatin1RulesUnder("\xEF\xBB\xBF# ident=set comment\n.gitignore text ident working-tree-encoding=ISO-8859-1\n", "# caf\xE9 \$Id\$\n*.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAWorkingTreeEncodingThatIsTheStringUnspecifiedCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('.gitattributes', ".gitignore working-tree-encoding=unspecified\n");
        $sandbox->git('add', '.gitattributes');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIdentEqualsSetAssignedAfterAnotherAttributeStillFailsAnExpandedRuleWrittenOverIt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', "  .gitignore text ident=set\n");
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->commitAll('chore: commit rules under a string ident value');
        $blob = trim($sandbox->git('rev-parse', ':.gitignore')->output);
        $sandbox->write('.gitignore', '$Id: '.$blob." \$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIdentEqualsSetEndedByANulStillFailsAnExpandedRuleWrittenOverIt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore ident=set\0\n");
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->commitAll('chore: commit rules under a string ident value ended by a NUL');
        $blob = trim($sandbox->git('rev-parse', ':.gitignore')->output);
        $sandbox->write('.gitignore', '$Id: '.$blob." \$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testARuleWrittenWithoutTheCharacterACharsetSuffixDropsFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "caf\u{e9}\n");
        $sandbox->commitAll('chore: commit a rule the charset cannot hold');
        $sandbox->write('.gitattributes', ".gitignore working-tree-encoding=ASCII//IGNORE\n");
        $sandbox->git('add', '.gitattributes');
        $sandbox->write('.gitignore', "caf\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAShiftedIso2022JpRuleThatEndsInALineEndCountsAsDiffering(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "\u{3042}\n");
        $sandbox->commitAll('chore: commit a rule with a line end');
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=ISO-2022-JP\n");
        $sandbox->git('add', '.gitattributes');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\e\$B\$\"\e(B\n", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnIdentEqualsSetRightAfterAQuotedPatternStillFailsAnExpandedRuleWrittenOverIt(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', "\".gitignore\"ident=set\n");
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->commitAll('chore: commit rules under a quoted pattern with a string ident value');
        $blob = trim($sandbox->git('rev-parse', ':.gitignore')->output);
        $sandbox->write('.gitignore', '$Id: '.$blob." \$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    #[RunInSeparateProcess]
    public function testALargeLatin1RuleFileIsCheckedOutWithinAModestMemoryLimit(): void
    {
        ini_set('memory_limit', '128M');
        $text = str_repeat("# example for an encoded ignore file\n", 110000);
        $attributes = ['working-tree-encoding' => 'ISO-8859-1', 'ident' => 'unspecified', 'text' => 'set', 'eol' => 'unspecified', 'crlf' => 'unspecified'];

        $bytes = new GitignoreCheckout()->bytesOf($text, str_repeat('a', 40), $attributes);

        self::assertGreaterThan(4_000_000, strlen($text));
        self::assertSame($text, $bytes);
    }

    public function testManyRuleFilesThatNeedALookalikeAreJudgedInLinearTime(): void
    {
        $values = ['working-tree-encoding' => 'unspecified', 'ident' => 'set', 'text' => 'set', 'eol' => 'unspecified', 'crlf' => 'unspecified'];
        $attributes = [];
        for ($index = 0; $index < 100_000; ++$index) {
            $attributes['folder-'.$index.'/.gitignore'] = $values;
        }
        $checkout = new GitignoreCheckout();

        $start = hrtime(true);
        $judged = $checkout->withAmbiguousValues($attributes, [static fn (): string => ".gitignore ident=set\n"]);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;

        self::assertSame(array_keys($attributes), array_keys($judged));
        self::assertSame([['switch or string', 'set']], array_values(array_unique(array_map(static fn (array $judgedValues): array => [$judgedValues['ident'], $judgedValues['text']], $judged), SORT_REGULAR)));
        self::assertLessThan(10.0, $seconds);
    }

    #[RunInSeparateProcess]
    public function testALargeIndexIsJudgedWithinAModestMemoryLimit(): void
    {
        $sandbox = $this->repositoryIgnoring("*.tmp\n");
        $sandbox->write('deep/er/.gitignore', "*.log\n");
        $sandbox->git('add', '--all');
        $sandbox->runScript('blob=$(git rev-parse :.gitignore) && seq -f "100644 $blob 0%.0f" 100000 399999 | sed "s/ 0\([0-9]*\)$/\tfile-\1.txt/" | git update-index --index-info');
        ini_set('memory_limit', '128M');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
        self::assertSame(300002, (int) $sandbox->runScript('git ls-files | wc -l')->output);

        $sandbox->write('deep/er/.gitignore', "*.txt\n");

        self::assertContains($this->differsFromIndex('deep/er/.gitignore'), $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    /** @return iterable<string, array{string, string}> */
    public static function stringValuesBesideTheOtherSwitch(): iterable
    {
        yield 'text=set beside a file under -text' => ["a/.gitignore text=set -crlf eol=crlf working-tree-encoding=IBM037\nb/.gitignore -text\n", "\x81\x0d\x25"];
        yield 'text=unset beside a file under text' => ["a/.gitignore text=unset eol=crlf working-tree-encoding=IBM037\nb/.gitignore text\n", "\x81\x25"];
        yield 'crlf=unset beside a file under crlf' => ["a/.gitignore crlf=unset eol=crlf working-tree-encoding=IBM037\nb/.gitignore crlf\n", "\x81\x25"];
        yield 'crlf=set beside a file under -crlf' => ["a/.gitignore crlf=set eol=crlf working-tree-encoding=IBM037\nb/.gitignore -crlf\n", "\x81\x0d\x25"];
    }

    // Two rule files can need the two words of one attribute, so a scan that keeps one word per attribute would take the string of the first file for the switch.
    #[DataProvider('stringValuesBesideTheOtherSwitch')]
    public function testAStringValueStaysAmbiguousBesideAFileUnderTheOtherSwitch(string $attributes, string $predictedForTheSwitch): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', $attributes);
        $sandbox->write('a/.gitignore', "\x81\x25");
        $sandbox->write('b/.gitignore', "*.tmp\n");
        $sandbox->commitAll('chore: commit an encoded rule file and a plain one');
        $sandbox->write('a/.gitignore', $predictedForTheSwitch);

        self::assertContains($this->differsFromIndex('a/.gitignore'), $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    #[RunInSeparateProcess]
    public function testALargeAttributesFileIsScannedWithinAModestMemoryLimit(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "*.log\n");
        $sandbox->write('.gitattributes', str_repeat("##\n", 2_750_000)."*.txt text\n");
        $sandbox->commitAll('chore: commit rules and a long attributes file');
        ini_set('memory_limit', '128M');

        self::assertSame([], $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    #[RunInSeparateProcess]
    public function testAnIdentEqualsSetOnTheLastLineOfALargeAttributesFileStillFailsAnExpandedRule(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->write('.gitattributes', str_repeat("##\n", 2_750_000).'.gitignore ident=set');
        $sandbox->commitAll('chore: commit a string ident value after a long comment');
        $sandbox->write('.gitignore', '$Id: '.trim($sandbox->git('rev-parse', ':.gitignore')->output)." \$\n");
        ini_set('memory_limit', '128M');

        self::assertSame([$this->differsFromIndex('.gitignore')], $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    #[RunInSeparateProcess]
    public function testManyLargeAttributesFilesAreScannedWithinAModestMemoryLimit(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "*.log\n");
        $this->writeLargeAttributesFiles($sandbox);
        $sandbox->commitAll('chore: commit rules and many long attributes files');
        ini_set('memory_limit', '128M');

        self::assertSame([], $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    #[RunInSeparateProcess]
    public function testAnIdentEqualsSetOnlyInTheLastOfManyAttributesFilesStillFailsAnExpandedRule(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $this->writeLargeAttributesFiles($sandbox);
        $sandbox->write('last/.gitignore', "\$Id\$\n");
        $sandbox->write('last/.gitattributes', '.gitignore ident=set');
        $sandbox->commitAll('chore: commit a string ident value after long attributes files');
        $sandbox->write('last/.gitignore', '$Id: '.trim($sandbox->git('rev-parse', ':last/.gitignore')->output)." \$\n");
        ini_set('memory_limit', '128M');

        self::assertSame([$this->differsFromIndex('last/.gitignore')], $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    #[RunInSeparateProcess]
    public function testManyAttributesEntriesAfterTheOneThatIsNeededAreJudgedWithinAModestMemoryLimit(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', "*.log\n");
        $sandbox->write('.gitattributes', ".gitignore working-tree-encoding=UTF-8 ident\n*.never ident=set\n");
        $sandbox->git('add', '--all');
        $sandbox->runScript('blob=$(git rev-parse :.gitattributes) && seq -f "100644 $blob 0%.0f" 100000 244999 | sed "s/ 0\([0-9]*\)$/\tfolder-\1\/.gitattributes/" | git update-index --index-info');
        ini_set('memory_limit', '128M');

        self::assertSame([], $sandbox->gateResult(new IgnoredFilesGate())->findings);
        self::assertSame(145002, (int) $sandbox->runScript('git ls-files | wc -l')->output);
    }

    public function testReplacingTheExpandedIdentRuleOfAPlainGitignoreWithTheStagedKeywordFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore ident\n");
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->commitAll('chore: commit an ident rule');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');
        $path = trim((string) file_get_contents($sandbox->root.'/.gitignore'));
        $sandbox->write($path, "tracked\n");
        $sandbox->git('add', '--force', '--', $path);
        $sandbox->git('commit', '--quiet', '--message', 'chore: track the path the expanded rule excludes');
        $sandbox->write('.gitignore', "\$Id\$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertStringStartsWith('$Id: ', $path);
        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', $path)->exitCode, 'git no longer excludes the tracked path');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testWritingTheExpandedIdentRuleOverAGitignoreWhoseIdentAttributeIsTheStringSetFailsTheGate(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore ident=set\n");
        $sandbox->write('.gitignore', "\$Id\$\n");
        $sandbox->write('$Id$', "tracked\n");
        $sandbox->git('add', '--force', '--', '.gitattributes', '.gitignore', '$Id$');
        $sandbox->git('commit', '--quiet', '--message', 'chore: track the path the unexpanded rule excludes');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');
        $blob = trim($sandbox->git('rev-parse', ':.gitignore')->output);
        $sandbox->write('.gitignore', '$Id: '.$blob." \$\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', '$Id$')->exitCode, 'git no longer excludes the tracked path');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAGitignoreWithoutAnIdKeywordUnderAnIdentAttributeThatIsTheStringSetPasses(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore ident=set\n");
        $sandbox->write('.gitignore', "*.log\n");
        $sandbox->commitAll('chore: commit rules under a string ident value');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testRemovingTheCarriageReturnThatEolCrlfWritesUnderATextAttributeThatIsTheStringUnsetFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesThatExcludeATrackedPathUnder('text=unset eol=crlf', "\x81\x0D\x25");
        $sandbox->write('.gitignore', "\x81\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', "\x81\x0D\x25")->exitCode, 'git no longer excludes the tracked path');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testACleanIbm037CheckoutUnderTheLegacyUnsetCrlfAttributeWithEolCrlfReportsOnlyTheTrackedPathItsRuleExcludes(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesThatExcludeATrackedPathUnder('-crlf eol=crlf', "\x81\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame("\x81\x25", file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame(['"\\201%": tracked, but .gitignore excludes it'], $this->fullFindingsOf($result));
    }

    public function testACarriageReturnInsertedUnderTheLegacyUnsetCrlfAttributeWithEolCrlfFailsTheGate(): void
    {
        $sandbox = $this->repositoryCheckingOutIbm037RulesThatExcludeATrackedPathUnder('-crlf eol=crlf', "\x81\x25");
        $sandbox->write('.gitignore', "\x81\x0D\x25");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame(1, $sandbox->git('check-ignore', '--no-index', '--', "\x81\x25")->exitCode, 'git no longer excludes the tracked path');
        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnEmptyGitignoreCheckedOutUnderUtf16LittleEndianWithByteOrderMarkPasses(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('UTF-16LE-BOM', '');

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame('', file_get_contents($sandbox->root.'/.gitignore'));
        self::assertSame('', $sandbox->git('status', '--porcelain')->output, 'the checkout is clean');
        self::assertSame([], $result->findings);
    }

    public function testAByteOrderMarkAloneOverAnEmptyUtf16LittleEndianGitignoreCountsAsDiffering(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesIn('UTF-16LE-BOM', '');
        $sandbox->write('.gitignore', "\xFF\xFE");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testAnUnstagedAttributesEditDoesNotChangeTheEncodingAnEncodedGitignoreIsReadIn(): void
    {
        $sandbox = $this->repositoryCheckingOutRulesInLatin1();
        $sandbox->write('.gitattributes', "*.md text\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testAGitlinkAtAGitignorePathGivesNoDifferingRuleFinding(): void
    {
        $sandbox = $this->repositoryWithAGitlinkNamedGitignore();

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([], $result->findings);
    }

    public function testAnUnstagedRuleEditBesideAGitlinkNamedGitignoreStillFailsTheGate(): void
    {
        $sandbox = $this->repositoryWithAGitlinkNamedGitignore();
        $sandbox->write('.gitignore', "*.bak\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('.gitignore')], $result->findings);
    }

    public function testARegularFileInPlaceOfAGitlinkNamedGitignoreFailsTheGate(): void
    {
        $sandbox = $this->repositoryWithAGitlinkNamedGitignore();
        $sandbox->write('sub/.gitignore', "!keep.log\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('sub/.gitignore')], $result->findings);
    }

    public function testARegularFileInPlaceOfATrackedSymlinkedGitignoreFailsTheGate(): void
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $sandbox->write('rules.txt', "*.txt\n");
        $sandbox->write('logs/keep.txt', "kept\n");
        $sandbox->symlink('logs/.gitignore', '../rules.txt');
        $sandbox->commitAll('chore: link the logs rules');
        unlink($sandbox->root.'/logs/.gitignore');
        $sandbox->write('logs/.gitignore', "*.tmp\n");

        $result = $sandbox->gateResult(new IgnoredFilesGate());

        self::assertSame([$this->differsFromIndex('logs/.gitignore')], $result->findings);
    }

    public function testRestoringADifferingRuleFileWithLiteralPathspecsKeepsTheEditOfASimilarlyNamedOne(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('build[1]/.gitignore', "*.log\n");
        $sandbox->write('build1/.gitignore', "*.tmp\n");
        $sandbox->commitAll('chore: add the rules');
        $sandbox->write('build[1]/.gitignore', "*.bak\n");
        $sandbox->write('build1/.gitignore', "*.trace\n");

        $sandbox->git('--literal-pathspecs', 'restore', '--', 'build[1]/.gitignore');

        self::assertSame("*.trace\n", file_get_contents($sandbox->root.'/build1/.gitignore'));
        self::assertSame([$this->differsFromIndex('build1/.gitignore')], $sandbox->gateResult(new IgnoredFilesGate())->findings);
    }

    private function repositoryExpandingTheIdentKeywordInTheRules(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore ident\n");
        $sandbox->write('.gitignore', "# \$Id\$\n*.log\n");
        $sandbox->commitAll('chore: expand the ident keyword in the rules');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryExpandingTheIdentKeywordInLatin1Rules(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text ident working-tree-encoding=ISO-8859-1\n");
        $sandbox->write('.gitignore', "# caf\xE9 \$Id\$\n*.log\n");
        $sandbox->commitAll('chore: expand the ident keyword in latin1 rules');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryKeepingADoubledDollarIdKeywordUnder(string $attributes, string $stagedRules): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', $stagedRules);
        $sandbox->commitAll('chore: commit rules with a doubled dollar sign');
        $sandbox->write('.gitattributes', $attributes);
        $sandbox->git('add', '.gitattributes');
        $sandbox->git('commit', '--quiet', '--message', 'chore: add the ident attribute');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutRulesInLatin1(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=ISO-8859-1\n");
        $sandbox->write('.gitignore', "caf\xE9.log\n");
        $sandbox->commitAll('chore: check out the rules in latin1');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutLatin1RulesUnder(string $attributes, string $rules): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', $attributes);
        $sandbox->write('.gitignore', $rules);
        $sandbox->commitAll('chore: check out the rules in latin1');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutRulesInUtf16LeBom(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding=UTF-16LE-BOM\n");
        $sandbox->write('.gitignore', "\xFF\xFE*\0.\0l\0o\0g\0\n\0");
        $sandbox->commitAll('chore: check out the rules in utf-16le with a byte order mark');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutRulesIn(string $encoding, string $rules): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text working-tree-encoding={$encoding}\n");
        $sandbox->write('.gitignore', $rules);
        $sandbox->commitAll('chore: name the default encoding for the rules');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutRulesInIbm037ThatExcludeATrackedPath(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore -text working-tree-encoding=IBM037\n");
        $sandbox->write('.gitignore', "\x81\x25");
        $sandbox->commitAll('chore: check out the rules in ibm037');
        $sandbox->write("\x81\x25", "tracked\n");
        $sandbox->git('add', '--force', '--', "\x81\x25");
        $sandbox->git('commit', '--quiet', '--message', 'chore: track a path the ibm037 rules exclude');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutIbm037RulesWithCrlfThatExcludeATrackedPath(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore text eol=crlf working-tree-encoding=IBM037\n");
        $sandbox->write('.gitignore', "\x81\x0D\x25");
        $sandbox->commitAll('chore: check out the rules in ibm037 with crlf');
        $sandbox->write("\x81\x0D\x25", "tracked\n");
        $sandbox->git('add', '--force', '--', "\x81\x0D\x25");
        $sandbox->git('commit', '--quiet', '--message', 'chore: track a path the ibm037 rules exclude');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutIbm037RulesThatExcludeATrackedPathUnder(string $attributes, string $checkedOut): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitattributes', ".gitignore {$attributes} working-tree-encoding=IBM037\n");
        $sandbox->write('.gitignore', "\x81\x25");
        $sandbox->write($checkedOut, "tracked\n");
        $sandbox->git('add', '--force', '--', '.gitattributes', '.gitignore', $checkedOut);
        $sandbox->git('commit', '--quiet', '--message', 'chore: track a path the ibm037 rules exclude');
        unlink($sandbox->root.'/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore');

        return $sandbox;
    }

    private function repositoryWithAGitlinkNamedGitignore(): Sandbox
    {
        $sandbox = $this->repositoryIgnoring("*.log\n");
        $commit = trim($sandbox->git('rev-parse', 'HEAD')->output);
        $sandbox->git('update-index', '--add', '--cacheinfo', '160000,'.$commit.',sub/.gitignore');

        return $sandbox;
    }

    private function repositoryCheckingOutRulesWithCrlf(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->git('config', 'core.autocrlf', 'false');
        $sandbox->write('.gitattributes', ".gitignore text eol=crlf\n");
        $sandbox->write('.gitignore', "*.log\n");
        $sandbox->write('sub dir/.gitignore', "*.tmp\n");
        $sandbox->commitAll('chore: check out the rules with crlf');
        unlink($sandbox->root.'/.gitignore');
        unlink($sandbox->root.'/sub dir/.gitignore');
        $sandbox->git('checkout', '--', '.gitignore', 'sub dir/.gitignore');

        return $sandbox;
    }

    private function writeLargeAttributesFiles(Sandbox $sandbox): void
    {
        $comments = str_repeat("# generated attributes for files in this directory\n", 180_000);

        foreach (range(0, 8) as $folder) {
            $sandbox->write("folder-{$folder}/.gitattributes", $comments);
        }
    }

    private function differsFromIndex(string $path): string
    {
        return $path.': working-tree .gitignore differs from the index; stage or revert it so the gate judges the rules that will be committed';
    }

    private function repositoryIgnoring(string $rules): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('.gitignore', $rules);
        $sandbox->commitAll('chore: ignore build output');

        return $sandbox;
    }

    /**
     * @return list<string>
     */
    private function fullFindingsOf(GateResult $result): array
    {
        $report = json_decode($result->toFullJson(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['findings'] ?? null);

        return array_values(array_filter($report['findings'], is_string(...)));
    }
}
