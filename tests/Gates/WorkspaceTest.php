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
    // Because these gate inputs name an exempt script only as workflow step text the gate tests read or fake, a fake docker's arguments, a fake written into a sandbox or the exemption's own end-to-end test, and never run or read the script itself.
    private const array PLACES_NAMING_AN_EXEMPT_EXECUTABLE = [
        'bin/install-check' => ['.github/workflows/install-check.yml', 'tests/Gates/InstallCheckWorkflowTest.php'],
        'bin/install-check-demo' => [],
        'bin/journey' => [],
        'bin/journey-alarm' => ['.github/workflows/install-check.yml', '.github/workflows/journeys.yml', 'tests/Gates/InstallCheckWorkflowTest.php'],
        'bin/journey-check' => [],
        'bin/journey-record' => ['.github/workflows/highlights.yml', 'tests/Gates/HighlightsWorkflowTest.php'],
        'bin/pages' => ['.github/workflows/highlights.yml', 'tests/Gates/HighlightsWorkflowTest.php', 'tests/Gates/TestsGateTest.php'],
        'bin/ui-check' => ['tests/Gates/TestsGateTest.php'],
    ];
    // Because these two files hold the exemption list and its pins, they name every exempt script.
    private const array FILES_HOLDING_THE_LIST = ['config/gates/src/Workspace.php', 'tests/Gates/WorkspaceTest.php'];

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
        yield 'an executable the gate tests analyze' => ['bin/probe'];
        yield 'an executable the gate tests run' => ['bin/console'];
        yield 'a new executable' => ['bin/tool'];
        yield 'the forge copy of the hardened git call' => ['src/Core/Git/Contract/HardenedGit.php'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function exemptExecutables(): iterable
    {
        foreach (Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE as $path) {
            yield $path => [$path];
        }
    }

    public function testEveryExemptExecutableHasItsPlacesPinned(): void
    {
        self::assertSame(array_keys(self::PLACES_NAMING_AN_EXEMPT_EXECUTABLE), Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE);
    }

    // Because a gate input that starts to run or read an exempt script would otherwise be skipped on a change that breaks it.
    #[DataProvider('exemptExecutables')]
    public function testAnExemptExecutableIsNamedOnlyAtItsPinnedPlaces(string $path): void
    {
        $home = dirname(__DIR__, 2);
        $directories = [];
        $files = [];
        foreach ([...Workspace::GATE_DEFINITIONS, ...Workspace::GATE_TEST_INPUTS] as $input) {
            if (is_dir($home.'/'.$input)) {
                $directories[] = $home.'/'.$input;
            } elseif (is_file($home.'/'.$input)) {
                $files[] = $input;
            }
        }

        foreach (new Finder()->files()->in($directories)->ignoreDotFiles(false)->ignoreVCS(true) as $file) {
            $files[] = substr($file->getPathname(), strlen($home) + 1);
        }

        $naming = [];
        foreach (array_unique($files) as $relative) {
            $skipped = in_array($relative, self::FILES_HOLDING_THE_LIST, true) || in_array($relative, Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE, true);

            if (!$skipped && 1 === preg_match('~'.preg_quote($path, '~').'(?![\w-])~', (string) file_get_contents($home.'/'.$relative))) {
                $naming[] = $relative;
            }
        }

        sort($naming);
        self::assertSame(self::PLACES_NAMING_AN_EXEMPT_EXECUTABLE[$path] ?? [], $naming, $path.' is named by a gate input outside its pinned places: take it off Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE, or pin the place if it only names the script');
    }

    public function testDeletingAnExemptExecutableRunsTheGateTests(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('bin/ui-check', "#!/bin/sh\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->git('rm', '--quiet', 'bin/ui-check');
        $sandbox->commitAll('chore: delete bin/ui-check');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    #[DataProvider('exemptExecutables')]
    public function testAChangeOnlyToAnExemptExecutableLeavesTheGateTestsOut(string $path): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write($path, "changed\n");
        $sandbox->commitAll('chore: change an exempt script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAChangeToAnExemptExecutableAndAnotherExecutableRunsTheGateTests(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write(Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE[0], "changed\n");
        $sandbox->write('bin/tool', "#!/bin/sh\n");
        $sandbox->commitAll('chore: change an exempt script and add a tool');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAChangeOnlyToTheApplicationLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('src/Core/Report/Domain/Report.php', "<?php\n");
        $sandbox->commitAll('feat: add a report');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
        self::assertFalse($this->workspace($sandbox, Mode::ChangedFilesOnly, 'main')->changesGateTests());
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
