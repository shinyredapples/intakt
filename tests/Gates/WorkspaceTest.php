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
    // Because every place a gate input names an exempt script is pinned by its line in this data file, which only this test reads, a new reference (a real read included) fails the pin test.
    private const string PINS = __DIR__.'/exempt-executable-pins.json';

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

    // Because a gate input that starts to run or read an exempt script would otherwise be skipped on a change that breaks it.
    #[DataProvider('exemptExecutables')]
    public function testAnExemptExecutableIsNamedOnlyAtItsPinnedPlaces(string $path): void
    {
        $pinned = array_map(static fn (array $pin): string => $pin['file'].': '.$pin['line'], array_values(array_filter(self::pins(), static fn (array $pin): bool => $path === $pin['path'])));
        $found = self::linesNaming($path);
        sort($pinned);
        sort($found);

        self::assertSame($pinned, $found, $path.' is named by a gate input outside its pinned lines: take it off Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE, or pin the line in tests/Gates/exempt-executable-pins.json if it only names the script');
    }

    public function testEveryPinNamesAnExemptExecutable(): void
    {
        foreach (self::pins() as $pin) {
            self::assertContains($pin['path'], Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE);
        }
    }

    #[DataProvider('exemptExecutables')]
    public function testDeletingAnExemptExecutableRunsTheGateTests(string $path): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write($path, "#!/bin/sh\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->git('rm', '--quiet', $path);
        $sandbox->commitAll('chore: delete an exempt script');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    #[DataProvider('exemptExecutables')]
    public function testAChangeOnlyToAnExemptExecutableLeavesTheGateTestsOut(string $path): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write($path, "#!/bin/sh\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write($path, "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('chore: change an exempt script');

        self::assertFalse($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because HighlightsRepositoryRowsTest assembles the real fragments, a deleted fragment can bring back a row it rejects.
    public function testAChangeToAnExemptExecutableAndAHighlightFragmentRunsTheGateTests(): void
    {
        $script = Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE[0];
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write($script, "#!/bin/sh\n");
        $sandbox->write('docs/highlights.d/1616-remove-shadow-mode.md', "fragment\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write($script, "#!/bin/sh\nexit 0\n");
        $sandbox->git('rm', '--quiet', 'docs/highlights.d/1616-remove-shadow-mode.md');
        $sandbox->commitAll('chore: change a script and drop a fragment');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    // Because a gate test that imports an application class or names a repository file outside the gate inputs would be skipped on a change that breaks it.
    public function testEveryRepositoryFileAGateTestImportsOrNamesIsAGateInput(): void
    {
        $home = dirname(__DIR__, 2);
        $inputs = [...Workspace::GATE_DEFINITIONS, ...Workspace::GATE_TEST_INPUTS, 'vendor/'];
        $uncovered = array_filter(self::repositoryFilesTheGateCodeNames($home), static fn (string $file): bool => !array_any($inputs, static fn (string $input): bool => str_starts_with($file.'/', $input)));

        self::assertSame([], array_values($uncovered), 'Add these to Workspace::REPOSITORY_FILES_THE_GATE_TESTS_READ');
    }

    /**
     * @return iterable<string, array{array<string, string>, list<string>}>
     */
    public static function pathsChangedBesideAnExemptScript(): iterable
    {
        yield 'the service configuration a borrowed kernel reads' => [['config/services.yaml' => "services:\n    local: ~\n"], []];
        yield 'a deleted docs ratchet entry' => [[], ['ratchet/docs/README.md.json']];
    }

    // Because gate tests read paths no list names (the borrowed kernel reads config/services.yaml, the docs gate test reads ratchet/docs), any other path beside an exempt script runs the pass, as on main.
    /**
     * @param array<string, string> $written
     * @param list<string>          $deleted
     */
    #[DataProvider('pathsChangedBesideAnExemptScript')]
    public function testAnyOtherPathBesideAnExemptScriptRunsTheGateTests(array $written, array $deleted): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('bin/pages', "#!/bin/sh\n");
        $sandbox->write('config/services.yaml', "services:\n");
        $sandbox->write('ratchet/docs/README.md.json', "{}\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write('bin/pages', "#!/bin/sh\nexit 0\n");
        foreach ($written as $path => $contents) {
            $sandbox->write($path, $contents);
        }

        foreach ($deleted as $path) {
            $sandbox->git('rm', '--quiet', $path);
        }

        $sandbox->commitAll('chore: change the pages script and more');

        self::assertTrue($this->workspace($sandbox, Mode::Full, 'main')->changesGateTests());
    }

    public function testAChangeOnlyToTwoExemptScriptsLeavesTheGateTestsOut(): void
    {
        [$first, $second] = Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE;
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write($first, "#!/bin/sh\n");
        $sandbox->write($second, "#!/bin/sh\n");
        $sandbox->commitAll('chore: start');
        $sandbox->git('switch', '--quiet', '--create', 'change');
        $sandbox->write($first, "#!/bin/sh\nexit 0\n");
        $sandbox->write($second, "#!/bin/sh\nexit 0\n");
        $sandbox->commitAll('chore: change two exempt scripts');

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

    /**
     * @return list<string>
     */
    private static function repositoryFilesTheGateCodeNames(string $home): array
    {
        $named = [];
        foreach (new Finder()->files()->in([$home.'/tests/Gates', $home.'/config/gates'])->exclude('Fixtures')->name('*.php') as $file) {
            preg_match_all('~^use Intakt\\\\(?!Gates\\\\|Tests\\\\Gates\\\\)([\w\\\\]+);~m', $file->getContents(), $imports);
            preg_match_all('~(?:__DIR__\.\'/\.\./\.\.|dirname\(__DIR__, 2\)\.\'|ROOT\.\'|HOME\.\')/([\w./-]+)\'~', $file->getContents(), $paths);
            foreach ($imports[1] as $class) {
                $named[] = str_starts_with($class, 'Tests\\') ? 'tests/'.str_replace('\\', '/', substr($class, 6)).'.php' : 'src/'.str_replace('\\', '/', $class).'.php';
            }

            array_push($named, ...$paths[1]);
        }

        return array_values(array_unique($named));
    }

    /**
     * @return list<array{path: string, file: string, line: string}>
     */
    private static function pins(): array
    {
        /** @var list<array{path: string, file: string, line: string}> $pins */
        $pins = json_decode((string) file_get_contents(self::PINS), true, flags: JSON_THROW_ON_ERROR);

        return $pins;
    }

    /**
     * @return list<string>
     */
    private static function linesNaming(string $path): array
    {
        $home = dirname(__DIR__, 2);
        $pattern = '~'.preg_quote($path, '~').'(?![\w-])~';
        $found = [];
        foreach (self::gateInputFiles($home) as $relative) {
            foreach (explode("\n", (string) file_get_contents($home.'/'.$relative)) as $line) {
                if (1 === preg_match($pattern, $line)) {
                    $found[] = $relative.': '.trim($line);
                }
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function gateInputFiles(string $home): array
    {
        $inputs = [...Workspace::GATE_DEFINITIONS, ...Workspace::GATE_TEST_INPUTS];
        $files = array_filter($inputs, static fn (string $input): bool => is_file($home.'/'.$input));
        $directories = array_map(static fn (string $input): string => $home.'/'.$input, array_filter($inputs, static fn (string $input): bool => is_dir($home.'/'.$input)));
        foreach (new Finder()->files()->in($directories)->ignoreDotFiles(false)->ignoreVCS(true) as $file) {
            $files[] = substr($file->getPathname(), strlen($home) + 1);
        }

        // Because the pins file only lists the names and the exempt scripts are what the scan protects, neither is a place that uses one.
        return array_values(array_filter(array_unique($files), static fn (string $relative): bool => self::PINS !== $home.'/'.$relative && !in_array($relative, Workspace::EXECUTABLES_THE_GATE_TESTS_LEAVE_ALONE, true)));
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
