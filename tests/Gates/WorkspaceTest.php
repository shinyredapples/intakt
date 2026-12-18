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
    // Because these tests only name the script inside a workflow command they compare or a stand-in they write into a sandbox, never the repository's copy, a change to it cannot break them.
    private const array SCRIPTS_NAMED_BUT_NOT_USED = [
        'tests/Gates/HighlightsWorkflowTest.php: bin/journey-record',
        'tests/Gates/HighlightsWorkflowTest.php: bin/pages',
        'tests/Gates/InstallCheckWorkflowTest.php: bin/install-check',
        'tests/Gates/InstallCheckWorkflowTest.php: bin/journey-alarm',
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
    }

    public function testAChangeOnlyToTheApplicationLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('src/Core/Report/Domain/Report.php', "<?php\n");
        $sandbox->commitAll('feat: add a report');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
        self::assertFalse($this->workspace($sandbox, Mode::ChangedFilesOnly, 'main')->changesGateTests());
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
    }

    public function testANewScriptNoGateTestUsesLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "base\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('bin/unused-report', "#!/bin/sh\n");
        $sandbox->commitAll('feat: add an unused report script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAScriptNoGateTestUsesBesideAReadmeEditLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('bin/pages', "#!/bin/sh\n");
        $sandbox->commitAll('fix: change the pages script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because a gate test or gate that runs or reads a script missing from the gate inputs would be skipped on a change that breaks it.
    public function testEveryScriptTheGateCodeNamesIsAGateInput(): void
    {
        $inputs = [...Workspace::GATE_DEFINITIONS, ...Workspace::GATE_TEST_INPUTS];
        $missing = array_filter(self::scriptsTheGateCodeNames(dirname(__DIR__, 2)), static fn (string $named): bool => !in_array(explode(': ', $named)[1], $inputs, true) && !in_array($named, self::SCRIPTS_NAMED_BUT_NOT_USED, true));

        self::assertSame([], array_values($missing), 'Add these scripts to Workspace::GATE_TEST_INPUTS');
    }

    public function testEveryScriptNamedButNotUsedIsStillNamed(): void
    {
        self::assertSame([], array_values(array_diff(self::SCRIPTS_NAMED_BUT_NOT_USED, self::scriptsTheGateCodeNames(dirname(__DIR__, 2)))));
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
    private static function scriptsTheGateCodeNames(string $home): array
    {
        $scripts = array_map(static fn (\SplFileInfo $script): string => 'bin/'.$script->getFilename(), iterator_to_array(new Finder()->files()->in($home.'/bin')->depth(0), false));
        $named = [];
        // Because this test lists its exceptions by name, its own file would name every one of them.
        foreach (new Finder()->files()->in([$home.'/tests/Gates', $home.'/config/gates'])->ignoreDotFiles(false)->notPath('~^WorkspaceTest\.php$~') as $file) {
            // Because a stand-in written into a sandbox replaces the repository's script there, that write is no use of it.
            $contents = (string) preg_replace('~->write\(\'bin/[\w-]+\'~', '', $file->getContents());
            // Because only names of scripts the repository holds count, vendor/bin/ tools, shebangs and stand-ins such as bin/tool fall away, and vendor/bin/ is excluded outright in case it shares a name.
            preg_match_all('~(?<!vendor/)\bbin/[\w-]+~', $contents, $references);
            foreach (array_intersect(array_unique($references[0]), $scripts) as $script) {
                $named[] = substr($file->getPathname(), strlen($home) + 1).': '.$script;
            }
        }

        sort($named);

        return $named;
    }

    private function branchOffABase(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "base\n");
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
