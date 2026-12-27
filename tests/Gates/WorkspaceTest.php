<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GitCall;
use Intakt\Gates\HardenedGitCall;
use Intakt\Gates\Mode;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use Intakt\Gates\Scope;
use Intakt\Gates\Workspace;
use PhpParser\Error;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\UseItem;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Finder\Finder;

#[CoversClass(Workspace::class)]
#[UsesClass(Scope::class)]
#[UsesClass(ProcessRunner::class)]
#[UsesClass(ProcessResult::class)]
#[UsesClass(GitCall::class)]
#[UsesClass(HardenedGitCall::class)]
final class WorkspaceTest extends SandboxTestCase
{
    private const array COMPANIONS_OF_5190 = [
        'README.md',
        'docs/architecture/highlights-page.md',
        'docs/architecture/journey-page.md',
        'docs/architecture/requirements.md',
        'docs/reference/user-manual.md',
        'ratchet/docs/docs/architecture/highlights-page.md.json',
        'ratchet/docs/docs/reference/user-manual.md.json',
        'tests/JourneyPage/PageLinks.php',
        'tests/JourneyPage/PageLinksFailed.php',
        'tests/JourneyPage/PageLinksTest.php',
        'tests/JourneyPage/PagesCommandTest.php',
    ];

    private const string GUARD = 'tests/Gates/WorkspaceTest.php';
    private const string SCRIPTS = 'bin/';
    // Because these lines name a script only in a workflow command a test compares and never read the repository's copy, they are no use of it (decision 2 of #5247); each excuses that one line, once.
    private const array SCRIPTS_NAMED_BUT_NOT_USED = [
        ['tests/Gates/HighlightsWorkflowTest.php', 'bin/pages', "private const string PAGES = 'bin/pages /page --recorded=/workspace/_journey-api';"],
        ['tests/Gates/HighlightsWorkflowTest.php', 'bin/journey-record', "private const string RECORD = 'bin/journey-record _journey-api';"],
        ['tests/Gates/HighlightsWorkflowTest.php', 'bin/journey-record', '// Because jekyll-build-pages and bin/journey-record read Pages, issues and pull requests, the build job may read them; only publish may write.'],
        ['tests/Gates/HighlightsWorkflowTest.php', 'bin/journey', "private const string JOURNEY = 'bin/journey';"],
        ['tests/Gates/InstallCheckWorkflowTest.php', 'bin/install-check', "'chmod +x bin/install-check; '.\$this->script('install-check', \$name),"],
        ['tests/Gates/InstallCheckWorkflowTest.php', 'bin/journey-alarm', "['intakt-ci:abc', 'sh', '/workspace/.github/ci/run-on-copy.sh', 'bin/journey-alarm', '--run=https://github.example/runs/1', '--install-check=/install-check/2026-11-28T03-41-00/report.json'],"],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function gateTestInputs(): iterable
    {
        yield 'the gate configuration' => ['config/gates/phpstan.neon'];
        yield 'a gate class' => ['config/gates/src/Gate.php'];
        yield 'bin/check' => ['bin/check'];
        yield 'composer.json' => ['composer.json'];
        yield 'composer.lock' => ['composer.lock'];
        yield 'the application PHPUnit configuration' => ['phpunit.dist.xml'];
        yield 'the gates PHPUnit configuration' => ['phpunit.gates.xml'];
        yield 'a gate test' => ['tests/Gates/NewTest.php'];
        yield 'a gate fixture' => ['tests/Gates/Fixtures/clean/src/New.php.fixture'];
        yield 'the CI image' => ['.github/ci/Dockerfile'];
        yield 'a workflow' => ['.github/workflows/ci.yml'];
        yield 'the showcase script' => ['docs/showcase/figures.sh'];
        yield 'the result script' => ['bin/check-result'];
        yield 'the console' => ['bin/console'];
        yield 'the highlights script' => ['bin/highlights'];
        yield 'the instance script' => ['bin/instance'];
        yield 'an executable the gates analyze' => ['bin/probe'];
        yield 'the forge copy of the hardened git call' => ['src/Core/Git/Contract/HardenedGit.php'];
        yield 'the call it returns' => ['src/Core/Git/Contract/GitCall.php'];
        yield 'the command of that call' => ['src/Core/Git/Contract/GitCommand.php'];
        yield 'the environment of that call' => ['src/Core/Git/Contract/GitEnvironment.php'];
        yield 'its refusal of attributes' => ['src/Core/Git/Contract/RepositoryAttributesRefused.php'];
        yield 'its refusal of a work tree' => ['src/Core/Git/Contract/WorkTreeInBareRepository.php'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function scriptsBeginningLikeAListedOne(): iterable
    {
        yield 'a gate test input' => ['bin/instance'];
        yield 'a gate definition' => ['bin/check'];
    }

    public function testAChangeOnlyToTheApplicationLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('src/Core/Report/Domain/Report.php', "<?php\n");
        $sandbox->commitAll('feat: add a report');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
        self::assertFalse($this->workspace($sandbox, Mode::ChangedFilesOnly, 'main')->changesGateTests());
    }

    // Because the gate tests load only the hardened git call from this folder, and the second pass would take the check job of any other change to its time limit.
    public function testAChangeToAnotherGitClassLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('src/Core/Git/Contract/BranchPushRequest.php', "<?php\n");
        $sandbox->write('src/Core/Git/UseCase/PushBranch/PushBranch.php', "<?php\n");
        $sandbox->commitAll('feat: push unfinished work');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAChangeOnlyToAScriptNoGateTestUsesLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('bin/pages', "#!/bin/sh\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('bin/pages', "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('fix: change the pages script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());

        self::assertTrue($sandbox->git('update-index', '--chmod=+x', self::SCRIPTS.'pages')->succeeded());
        $sandbox->git('commit', '--quiet', '--message=fix: make the pages script executable');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because the guard reads which files exist in `bin/`, a new script runs the pass, so a name that matches a stand-in in a gate test fails on the pull request that adds it. The name is built here, so this file does not read the script.
    public function testANewScriptRunsTheGateTests(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write(self::SCRIPTS.'tool', "#!/bin/sh\n");
        $sandbox->commitAll('feat: add a tool script');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function scriptListingChanges(): iterable
    {
        yield 'a deleted script' => [['rm', '--quiet', self::SCRIPTS.'pages']];
        yield 'a renamed script' => [['mv', self::SCRIPTS.'pages', self::SCRIPTS.'pages-old']];
    }

    /**
     * @param list<string> $change
     */
    #[DataProvider('scriptListingChanges')]
    public function testADeletedOrRenamedScriptRunsTheGateTests(array $change): void
    {
        $sandbox = $this->branchOffABase('pages');
        $sandbox->git(...$change);
        $sandbox->git('commit', '--quiet', '--message=chore: move the pages script');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAnUncommittedNewScriptRunsTheGateTests(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write(self::SCRIPTS.'tool', "#!/bin/sh\n");

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAScriptNoGateTestUsesBesideAReadmeEditLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase('pages');
        $sandbox->write('bin/pages', "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('fix: change the pages script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function scriptEditsBesideOtherWork(): iterable
    {
        yield 'a highlight fragment' => [['docs/highlights.d/1616-remove-shadow-mode.md']];
        yield 'a source file' => [['src/Core/Report/Domain/Report.php']];
        yield 'a page in a deeper prose folder' => [['docs/architecture/deeper/page.md']];
        yield 'a fixture below the page tests' => [['tests/JourneyPage/Fixtures/page.php']];
        yield 'a guide page' => [['docs/guide/the-journey-of-a-task.md']];
        yield 'the companions of #5190 and one more path' => [[...self::COMPANIONS_OF_5190, 'composer.json.dist']];
    }

    /**
     * @param list<string> $others
     */
    #[DataProvider('scriptEditsBesideOtherWork')]
    public function testAScriptEditBesideAnotherPathRunsTheGateTests(array $others): void
    {
        $sandbox = $this->branchOffABase('pages');
        $sandbox->write('bin/pages', "#!/bin/sh\nexit 0\n");
        foreach ($others as $path) {
            $sandbox->write($path, "changed\n");
        }
        $sandbox->commitAll('fix: change the pages script and more');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because the paths #5190 changed beside its pages script are all checked on every check, the mix skips the pass.
    public function testAScriptEditBesideCompanionsLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase('pages');
        $sandbox->write('bin/pages', "#!/bin/sh\nexit 0\n");
        foreach (self::COMPANIONS_OF_5190 as $path) {
            $sandbox->write($path, "changed\n");
        }
        $sandbox->commitAll('fix: change the pages script and its pages');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because a companion skips the pass only while its own check runs on every check: the docs gate reads the prose pages and their lists, and the ordinary PHPUnit pass runs the page tests. Review Workspace::COMPANIONS whenever this fails or the gate tests change.
    public function testTheCompanionsAreCheckedOnEveryCheck(): void
    {
        $root = dirname(__DIR__, 2);
        $suite = (string) file_get_contents($root.'/phpunit.dist.xml');

        self::assertStringContainsString('<directory>tests</directory>', $suite);
        self::assertStringNotContainsString('<exclude>tests/JourneyPage', $suite);
        self::assertStringContainsString('new DocsGate(', (string) file_get_contents($root.'/config/gates/src/CheckCommand.php'));
        foreach (self::COMPANIONS_OF_5190 as $path) {
            self::assertMatchesRegularExpression(Workspace::COMPANIONS, $path);
        }
    }

    // Because a gate test or gate that runs or reads a script missing from the gate inputs would be skipped on a change that breaks it.
    public function testEveryScriptTheGateCodeNamesIsAGateInput(): void
    {
        self::assertSame([], self::unlistedScriptReads(dirname(__DIR__, 2)), 'Add these scripts to Workspace::GATE_TEST_INPUTS');
    }

    // Because a gate test that loads a class missing from the gate inputs would be skipped on a change that breaks it.
    public function testEveryGitClassTheGateCodeLoadsIsAGateInput(): void
    {
        $loaded = self::gitClassesTheGateCodeLoads(dirname(__DIR__, 2));

        self::assertContains('src/Core/Git/Contract/HardenedGit.php', $loaded);
        self::assertSame([], array_values(array_diff($loaded, Workspace::GATE_TEST_INPUTS)), 'Add these classes to Workspace::HARDENED_GIT');
    }

    public function testTheScanFollowsTheGitClassesALoadedOneNames(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/gates/read.php', "<?php\n");
        $sandbox->write('tests/Gates/ReadTest.php', "<?php\nuse Intakt\\Core\\Git\\Contract\\First;\n");
        $sandbox->write('src/Core/Git/Contract/First.php', "<?php\nfinal class First { public Second \$next; }\n");
        $sandbox->write('src/Core/Git/Contract/Second.php', "<?php\nuse Intakt\\Core\\Git\\Domain\\Third;\n");
        $sandbox->write('src/Core/Git/Domain/Third.php', "<?php\n");
        $sandbox->write('src/Core/Git/Contract/Unused.php', "<?php\n");

        self::assertSame(['src/Core/Git/Contract/First.php', 'src/Core/Git/Contract/Second.php', 'src/Core/Git/Domain/Third.php'], self::gitClassesTheGateCodeLoads($sandbox->root));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function importsOfAGitClass(): iterable
    {
        yield 'a grouped import' => ['use Intakt\Core\Git\Contract\{First, Missing};'];
        yield 'a grouped import from a namespace above' => ['use Intakt\Core\{Git\Contract\First, Missing};'];
        yield 'an imported namespace' => ['use Intakt\Core\Git\Contract; Contract\First::run();'];
        yield 'an imported namespace with an alias' => ['use Intakt\Core\Git\Contract as Forge; new Forge\First();'];
        yield 'a full name in a string' => ["\$class = 'Intakt\Core\Git\Contract\First';"];
        yield 'a full name with escaped backslashes in a string' => [<<<'PHP'
            $class = 'Intakt\\Core\\Git\\Contract\\First';
            PHP];
        yield 'a full name before a line break in a string' => [<<<'PHP'
            $text = "Intakt\\Core\\Git\\Contract\\First\nnext";
            PHP];
        yield 'a full name before a line break in a string with a variable' => [<<<'PHP'
            $text = "$first Intakt\\Core\\Git\\Contract\\First\nnext";
            PHP];
        yield 'a full name with its backslashes as character codes in a string' => [<<<'PHP'
            $class = "Intakt\x5cCore\x5cGit\x5cContract\x5cFirst";
            PHP];
    }

    #[DataProvider('importsOfAGitClass')]
    public function testTheScanFindsAGitClassHoweverGateCodeNamesIt(string $code): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/gates/read.php', "<?php\n");
        $sandbox->write('tests/Gates/ReadTest.php', "<?php\n".$code."\n");
        $sandbox->write('src/Core/Git/Contract/First.php', "<?php\n");
        $sandbox->write('src/Core/Git/Contract/Unused.php', "<?php\n");

        self::assertSame(['src/Core/Git/Contract/First.php'], self::gitClassesTheGateCodeLoads($sandbox->root));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonNamingAGitClass(): iterable
    {
        yield 'a full name' => ['{"class": "Intakt\\\\Core\\\\Git\\\\Contract\\\\First"}'];
        yield 'a full name before a line break' => ['{"text": "Intakt\\\\Core\\\\Git\\\\Contract\\\\First\nnext"}'];
        yield 'a full name before a character code' => ['{"text": "Intakt\\\\Core\\\\Git\\\\Contract\\\\First\u0020next"}'];
    }

    #[DataProvider('jsonNamingAGitClass')]
    public function testTheScanFindsAGitClassNamedInAJsonFile(string $json): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/gates/read.php', "<?php\n");
        $sandbox->write('tests/Gates/read.json', $json);
        $sandbox->write('src/Core/Git/Contract/First.php', "<?php\n");

        self::assertSame(['src/Core/Git/Contract/First.php'], self::gitClassesTheGateCodeLoads($sandbox->root));
    }

    public function testTheScanFollowsAGroupedImportOfALoadedGitClass(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/gates/read.php', "<?php\n");
        $sandbox->write('tests/Gates/ReadTest.php', "<?php\nuse Intakt\\Core\\Git\\Contract\\First;\n");
        $sandbox->write('src/Core/Git/Contract/First.php', "<?php\nuse Intakt\\Core\\Git\\Domain\\{Third};\n");
        $sandbox->write('src/Core/Git/Domain/Third.php', "<?php\n");

        self::assertSame(['src/Core/Git/Contract/First.php', 'src/Core/Git/Domain/Third.php'], self::gitClassesTheGateCodeLoads($sandbox->root));
    }

    public function testAGateFileThatCannotBeParsedFailsTheScan(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('config/gates/read.php', "<?php\n");
        $sandbox->write('tests/Gates/ReadTest.php', "<?php\nuse Intakt\\Core\\Git\\{;\n");

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessageIsOrContains('tests/Gates/ReadTest.php cannot be parsed');

        self::gitClassesTheGateCodeLoads($sandbox->root);
    }

    public function testEveryScriptNamedButNotUsedIsStillNamed(): void
    {
        self::assertSame([], self::exceptionsWithoutTheirLine(dirname(__DIR__, 2)));
    }

    // Because an exception excuses a line, not a script (the line names it in a workflow command and never reads the repository's copy), the check follows the line alone, whether or not the script exists (the sandbox holds none); adding, deleting or renaming the script runs the pass but never decides it.
    public function testAnExceptionIsHeldByItsLineAndNotByItsScript(): void
    {
        $sandbox = $this->emptySandbox();
        $lines = [];
        foreach (self::SCRIPTS_NAMED_BUT_NOT_USED as [$file, , $line]) {
            $lines[$file][] = '    '.$line;
        }
        foreach ($lines as $file => $named) {
            $sandbox->write($file, "<?php\n".implode("\n", $named)."\n");
        }

        self::assertSame([], self::exceptionsWithoutTheirLine($sandbox->root));

        $emptied = self::SCRIPTS_NAMED_BUT_NOT_USED[0][0];
        $sandbox->write($emptied, "<?php\n");
        $ofTheFile = array_filter(self::SCRIPTS_NAMED_BUT_NOT_USED, static fn (array $exception): bool => $emptied === $exception[0]);

        self::assertSame(self::lines($ofTheFile), self::exceptionsWithoutTheirLine($sandbox->root));
    }

    // Because the scan has to see every literal read: a dotted, hidden or punctuated name, one holding the scan's own `: ` delimiter, a path ending in the repository's script, a path built from a root folder by concatenation (across any spaces, tabs or line breaks before the quote) or interpolation (any root ending, an index or property included), a script in a folder of bin/, a second copy of an excused line, and this file itself outside its list of exceptions; a shebang, a quoted or backticked system path or one after /usr/, also an array element on its own line, is no read. The stand-in names are no scripts of the repository, so the repository's own scan skips them.
    public function testTheScanReportsEveryUnlistedRead(): void
    {
        $sandbox = $this->emptySandbox();
        $excused = self::SCRIPTS_NAMED_BUT_NOT_USED[0];
        $delimited = implode(': ', ['bin/check', 'report']);
        foreach (['bin/stand-in', 'bin/stand-in.sh', 'bin/stand-in-two', 'bin/stand-in+csv', 'bin/.stand-in', 'bin/sh', 'bin/tools/stand-in', $delimited, $excused[1]] as $script) {
            $sandbox->write($script, "#!/bin/sh\n");
        }
        $sandbox->write('config/gates/read.php', "<?php require 'bin/stand-in.sh'; require 'bin/stand-in-two';\nrequire 'bin/stand-in+csv';\nrequire 'bin/.stand-in';\n#!/bin/sh\nexec('/usr/bin/sh');\nexec('/bin/sh');\nexec('/workspace/bin/sh');\nrequire '{$delimited}';\nrequire 'bin/tools/stand-in';\n".<<<'PHP'
            exec($root.'/bin/stand-in');
            exec($this->workspace->root . '/bin/stand-in');
            exec($this->home.'/bin/stand-in-two');
            exec("{$root}/bin/stand-in");
            exec("$root/bin/stand-in");
            exec("$roots[0]/bin/stand-in");
            exec("{$roots['x']}/bin/stand-in");
            exec("$this->root/bin/stand-in");
            exec("${root}/bin/stand-in");
            `/bin/sh`;
            exec($spaced .  '/bin/stand-in');
            exec($broken .
                '/bin/stand-in');
            $shells = [
                '/bin/sh',
                '/bin/sh',
            ];
            PHP."\nexec(\$tabbed .\t'/bin/stand-in');\nexec(\$windows .\r\n    '/bin/stand-in');\n");
        $sandbox->write(self::GUARD, "<?php\n    private const array SCRIPTS_NAMED_BUT_NOT_USED = [\n        'bin/stand-in-two',\n    ];\nrequire 'bin/stand-in';\n");
        $sandbox->write($excused[0], "<?php\n{$excused[2]}\n{$excused[2]}\nrequire 'bin/stand-in';\n");

        self::assertSame([
            "config/gates/read.php: bin/.stand-in: require 'bin/.stand-in';",
            "config/gates/read.php: {$delimited}: require '{$delimited}';",
            "config/gates/read.php: bin/sh: exec('/workspace/bin/sh');",
            "config/gates/read.php: bin/stand-in+csv: require 'bin/stand-in+csv';",
            "config/gates/read.php: bin/stand-in-two: <?php require 'bin/stand-in.sh'; require 'bin/stand-in-two';",
            'config/gates/read.php: bin/stand-in-two: exec($this->home.\'/bin/stand-in-two\');',
            "config/gates/read.php: bin/stand-in.sh: <?php require 'bin/stand-in.sh'; require 'bin/stand-in-two';",
            'config/gates/read.php: bin/stand-in: exec("$root/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec("$roots[0]/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec("$this->root/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec("${root}/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec("{$roots[\'x\']}/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec("{$root}/bin/stand-in");',
            'config/gates/read.php: bin/stand-in: exec($broken . \'/bin/stand-in\');',
            'config/gates/read.php: bin/stand-in: exec($root.\'/bin/stand-in\');',
            'config/gates/read.php: bin/stand-in: exec($spaced . \'/bin/stand-in\');',
            'config/gates/read.php: bin/stand-in: exec($tabbed . \'/bin/stand-in\');',
            'config/gates/read.php: bin/stand-in: exec($this->workspace->root . \'/bin/stand-in\');',
            'config/gates/read.php: bin/stand-in: exec($windows . \'/bin/stand-in\');',
            "config/gates/read.php: bin/tools/stand-in: require 'bin/tools/stand-in';",
            $excused[0].': '.$excused[1].': '.$excused[2],
            $excused[0].": bin/stand-in: require 'bin/stand-in';",
            self::GUARD.": bin/stand-in: require 'bin/stand-in';",
        ], self::unlistedScriptReads($sandbox->root));
    }

    // Because a script whose name begins with a listed one is not the listed one, an edit to it alone skips the pass, while the listed script itself still runs it. The name is built here, because a script that later takes a name written out in this file would count as read by it.
    #[DataProvider('scriptsBeginningLikeAListedOne')]
    public function testAScriptBeginningLikeAListedOneLeavesTheGateTestsOut(string $listed): void
    {
        $name = basename($listed);
        $sandbox = $this->branchOffABase($name, $name.'-report');
        $sandbox->write($listed.'-report', "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('fix: change a script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());

        $sandbox->write($listed, "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('fix: change a listed script');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    #[DataProvider('gateTestInputs')]
    public function testAChangeToAGateTestInputRunsTheGateTests(string $path): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write($path, "changed\n");
        $sandbox->commitAll('chore: change '.$path);

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAnUncommittedGateTestRunsTheGateTests(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('tests/Gates/NewTest.php', "<?php\n");

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testTheBaseItselfRunsTheGateTests(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "base\n");
        $sandbox->commitAll('chore: start');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAMissingBaseRunsTheGateTests(): void
    {
        $sandbox = $this->branchOffABase();

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'missing')->changesGateTests());
    }

    public function testATreeWithoutGitRunsTheGateTests(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Core/Report/Domain/Report.php', "<?php\n");

        self::assertTrue($this->workspace($sandbox, Mode::Full, null)->changesGateTests());
    }

    /**
     * @return list<string>
     */
    private static function gitClassesTheGateCodeLoads(string $home): array
    {
        $named = [];
        foreach (new Finder()->files()->in([$home.'/tests/Gates', $home.'/config/gates']) as $file) {
            $named = [...$named, ...self::gitClassesNamedIn($home, substr($file->getPathname(), strlen($home) + 1), $file->getContents())];
        }

        $loaded = [];
        while (null !== $class = array_shift($named)) {
            if (!in_array($class, $loaded, true)) {
                $loaded[] = $class;
                $code = (string) file_get_contents($home.'/'.$class);
                $named = [...$named, ...self::gitClassesNamedIn($home, $class, $code), ...self::neighborsNamedIn($home, $class, $code)];
            }
        }
        sort($loaded);

        return $loaded;
    }

    // Because the parser reads no file of another type, and the text scan stops at the brace of a grouped import, a class counts when either one finds it.
    /**
     * @return list<string>
     */
    private static function gitClassesNamedIn(string $home, string $file, string $code): array
    {
        $names = [...self::namesWrittenIn($code), ...(str_ends_with($file, '.php') ? self::namesParsedIn($file, $code) : [])];
        $classes = array_filter(array_unique($names), static fn (string $name): bool => str_starts_with($name, 'Intakt\Core\Git\\'));
        $paths = array_map(static fn (string $name): string => 'src/'.str_replace('\\', '/', substr($name, strlen('Intakt\\'))).'.php', $classes);

        return array_values(array_filter($paths, static fn (string $path): bool => is_file($home.'/'.$path)));
    }

    // Because a string literal or a JSON file escapes each backslash of a name, a run of them counts as one, and because an escape such as `\n` right after a name reads as one more part of it, each name counts without its last parts too.
    /**
     * @return list<string>
     */
    private static function namesWrittenIn(string $text): array
    {
        preg_match_all('~Intakt(?:\\\\+\w+)+~', $text, $written);

        $names = [];
        foreach ($written[0] as $name) {
            $parts = (array) preg_split('~\\\\+~', $name);
            for ($length = count($parts); $length > 1; --$length) {
                $names[] = implode('\\', array_slice($parts, 0, $length));
            }
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    private static function namesParsedIn(string $file, string $code): array
    {
        try {
            $nodes = new NodeTraverser(new NameResolver())->traverse(new ParserFactory()->createForNewestSupportedVersion()->parse($code) ?? []);
        } catch (Error $error) {
            self::fail($file.' cannot be parsed: '.$error->getMessage());
        }

        $finder = new NodeFinder();
        $names = array_map(static fn (Name $name): string => $name->toString(), $finder->findInstanceOf($nodes, Name::class));
        // Because the resolver leaves the names of a grouped import without their prefix.
        foreach ($finder->findInstanceOf($nodes, GroupUse::class) as $group) {
            $names = [...$names, ...array_map(static fn (UseItem $item): string => $group->prefix->toString().'\\'.$item->name->toString(), $group->uses)];
        }
        // Because a literal can spell a backslash or a letter of a name as an escape such as `\x5c`, its decoded value is read too.
        foreach ([...$finder->findInstanceOf($nodes, String_::class), ...$finder->findInstanceOf($nodes, InterpolatedStringPart::class)] as $literal) {
            $names = [...$names, ...self::namesWrittenIn($literal->value)];
        }

        return array_values($names);
    }

    // Because a class of the same namespace needs no import, every word that is the name of a file beside the class counts.
    /**
     * @return list<string>
     */
    private static function neighborsNamedIn(string $home, string $class, string $code): array
    {
        preg_match_all('~\w+~', $code, $words);
        $paths = array_map(static fn (string $word): string => dirname($class).'/'.$word.'.php', array_values(array_unique($words[0])));

        return array_values(array_filter($paths, static fn (string $path): bool => is_file($home.'/'.$path)));
    }

    /**
     * @return list<string>
     */
    private static function unlistedScriptReads(string $home): array
    {
        $inputs = [...Workspace::GATE_DEFINITIONS, ...Workspace::GATE_TEST_INPUTS];
        $unlisted = array_filter(self::scriptReads($home), static fn (array $read): bool => !in_array($read[1], $inputs, true));
        $reads = self::lines(self::withoutEach(array_values($unlisted), self::SCRIPTS_NAMED_BUT_NOT_USED));
        sort($reads);

        return $reads;
    }

    // Because names in Workspace's own lists and in this test's cases are the list itself, not evidence that gate code uses a script, the scan only finds scripts missing from the list and never proves an entry is needed; it returns each read as file, script and trimmed line, once per line, kept apart until filtered since a name may hold any character.
    /**
     * @return list<array{string, string, string}>
     */
    private static function scriptReads(string $home): array
    {
        $scripts = self::scriptsIn($home);
        $reads = [];
        foreach (new Finder()->files()->in([$home.'/tests/Gates', $home.'/config/gates'])->ignoreDotFiles(false) as $file) {
            $relative = substr($file->getPathname(), strlen($home) + 1);
            // Because a concatenation may space or break its line before the quoted path, the whitespace between a `.` and a quote that leads into a `/` becomes one space first, so the path reads on the line of its `.` and the one-space form reads as before (decision 1 of round 5).
            $joined = (string) preg_replace('~\.\s+(?=[\'"]/)~', '. ', self::withoutTheExceptions($relative, $file->getContents()));
            foreach (explode("\n", $joined) as $line) {
                foreach (self::scriptsALineReads($line, $scripts) as $script) {
                    $reads[] = [$relative, $script, trim($line)];
                }
            }
        }

        return $reads;
    }

    /**
     * @return list<string>
     */
    private static function exceptionsWithoutTheirLine(string $home): array
    {
        $missing = array_filter(self::SCRIPTS_NAMED_BUT_NOT_USED, static function (array $exception) use ($home): bool {
            $file = $home.'/'.$exception[0];

            return !is_file($file) || !in_array($exception[2], array_map(trim(...), explode("\n", (string) file_get_contents($file))), true);
        });

        return self::lines(array_values($missing));
    }

    /**
     * @param list<array{string, string, string}> $exceptions
     *
     * @return list<string>
     */
    private static function lines(array $exceptions): array
    {
        return array_map(static fn (array $exception): string => implode(': ', $exception), $exceptions);
    }

    /**
     * @param list<array{string, string, string}> $reads
     * @param list<array{string, string, string}> $removed
     *
     * @return list<array{string, string, string}>
     */
    private static function withoutEach(array $reads, array $removed): array
    {
        // Because one entry stands for one line, it takes away one read only, so a copy of an excused line elsewhere in the file is still reported.
        foreach ($removed as $entry) {
            $at = array_search($entry, $reads, true);
            if (false !== $at) {
                unset($reads[$at]);
            }
        }

        return array_values($reads);
    }

    /**
     * @return list<string>
     */
    private static function scriptsIn(string $home): array
    {
        $scripts = [];
        // Because a script may sit in a folder of bin/, every level is listed, each script by its path from the repository (decision 2 of round 4).
        foreach (new Finder()->files()->in($home.'/bin')->ignoreDotFiles(false) as $executable) {
            $scripts[] = self::SCRIPTS.$executable->getRelativePathname();
        }

        return $scripts;
    }

    // Because the exceptions have to name the lines they excuse, only their own list in this file is left out of the scan, never the rest of it.
    private static function withoutTheExceptions(string $relative, string $contents): string
    {
        return self::GUARD === $relative ? (string) preg_replace('~^\s*private const array SCRIPTS_NAMED_BUT_NOT_USED = \[\n.*?^\s*\];$~ms', '', $contents) : $contents;
    }

    /**
     * @param list<string> $scripts
     *
     * @return list<string>
     */
    private static function scriptsALineReads(string $line, array $scripts): array
    {
        // Because a stand-in written into a sandbox replaces the repository's script there, that write is no use of it.
        $read = (string) preg_replace('~->write\(\'bin/[^\']+\'~', '', $line);
        // Because only names of scripts the repository holds count, vendor/bin/ tools fall away, and so does a name after /usr/ or right after a `/` that starts the line or follows whitespace, a quote or a `!` (a shebang or system path, decision 2 of #5247), unless a concatenation (`.'/bin/`) leads into that `/`. After any other character before the `/`, as at the end of an interpolated root (`$root/bin/`, `{$root}/bin/`, `$roots[0]/bin/`), the path is built from a root folder and reaches the repository's script, so it is a read (decision 1 of round 6). The names themselves are searched, the longest first, so any character a file name may hold is read and a name that begins another one is not taken for it; a sentence's closing dot ends a name.
        usort($scripts, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $names = implode('|', array_map(static fn (string $script): string => preg_quote($script, '~'), $scripts));
        preg_match_all('~(?<!vendor/)(?<!usr/)(?:(?<!/)|(?<=[^\s\'"`!]/)|(?<=\.[\'"]/)|(?<=\. [\'"]/))\b(?:'.$names.')(?![\w-]|\.\w)~', $read, $references);

        return array_values(array_unique($references[0]));
    }

    private function branchOffABase(string ...$scripts): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "base\n");
        foreach ($scripts as $script) {
            $sandbox->write(self::SCRIPTS.$script, "#!/bin/sh\n");
        }
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('README.md', "changed\n");
        $sandbox->commitAll('docs: change the readme');

        return $sandbox;
    }

    private function workspace(Sandbox $sandbox, Mode $mode, ?string $base): Workspace
    {
        return new Workspace($sandbox->root, dirname(__DIR__, 2), $mode, $base);
    }
}
