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
    // Because the gate tests name these only in workflow step text, a fake docker's arguments or a fake written into a sandbox, and never run or read the script itself.
    private const array EXECUTABLES_ONLY_NAMED = ['bin/install-check', 'bin/journey-alarm', 'bin/journey-record', 'bin/pages'];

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
        yield 'the forge copy of the hardened git call' => ['src/Core/Git/Contract/HardenedGit.php'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function executablesTheGateTestsUse(): iterable
    {
        $home = dirname(__DIR__, 2);
        $code = '';
        foreach (new Finder()->files()->in([$home.'/tests/Gates', $home.'/config/gates'])->exclude('Fixtures')->name('*.php')->sortByName() as $file) {
            $code .= $file->getContents();
        }

        foreach (new Finder()->files()->in($home.'/bin')->depth(0)->sortByName() as $executable) {
            $path = 'bin/'.$executable->getFilename();

            if (!in_array($path, self::EXECUTABLES_ONLY_NAMED, true) && 1 === preg_match('~'.preg_quote($path, '~').'(?![\w-])~', $code)) {
                yield $path => [$path];
            }
        }
    }

    // Because a narrowed list that misses an executable a gate test runs or reads would skip the gates pass on a change that breaks that test.
    #[DataProvider('executablesTheGateTestsUse')]
    public function testAChangeToAnExecutableTheGateTestsUseRunsTheGateTests(string $path): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write($path, "changed\n");
        $sandbox->commitAll('chore: change '.$path);

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests(), $path.' is used by a gate test but missing from Workspace::GATE_TEST_INPUTS');
    }

    public function testAChangeOnlyToAnExecutableTheGateTestsLeaveAloneLeavesTheGateTestsOut(): void
    {
        $sandbox = $this->branchOffABase();
        $sandbox->write('bin/pages', "changed\n");
        $sandbox->commitAll('chore: change bin/pages');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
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
