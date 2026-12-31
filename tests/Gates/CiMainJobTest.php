<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-type Step array{name?: string, id?: string, if?: string, run?: string, env?: array<string, string|int>, uses?: string, with?: array<string, string|int|bool>}
 * @phpstan-type Job array{name?: string, if?: string, needs?: string|list<string>, 'timeout-minutes'?: int, permissions?: array<string, string>, strategy?: array<string, mixed>, services?: array<string, mixed>, steps?: list<Step>}
 * @phpstan-type WorkflowFile array{permissions: array<string, string>, jobs: array<string, Job>}
 */
#[CoversNothing]
final class CiMainJobTest extends SandboxTestCase
{
    private const string WORKFLOW = __DIR__.'/../../.github/workflows/ci.yml';

    private const string INTO_MAIN = "github.event_name == 'pull_request' && github.base_ref == 'main'";

    private const string TREE = '0123456789012345678901234567890123456789';

    private const string GUARD = "(github.event.pull_request.head.repo.full_name == github.repository || (github.event_name == 'push' && github.ref == 'refs/heads/main') || needs.ref.outputs.main == 'true')";

    // Every part of an engine has its job here: a part without one would leave its tests out unnoticed.
    private const array ENGINE_JOBS = [
        ['engine' => 'mysql', 'part' => '1/2'],
        ['engine' => 'mysql', 'part' => '2/2'],
        ['engine' => 'mariadb', 'part' => '1/2'],
        ['engine' => 'mariadb', 'part' => '2/2'],
        ['engine' => 'postgresql', 'part' => '1/2'],
        ['engine' => 'postgresql', 'part' => '2/2'],
    ];

    public function testTheMainJobRunsOnAPushOnlyAndOnlyReadsActions(): void
    {
        $job = $this->job('main');

        self::assertSame("github.event_name == 'push'", $job['if'] ?? null);
        self::assertSame(['contents' => 'read', 'actions' => 'read'], $job['permissions'] ?? null);
        self::assertSame(['contents' => 'read'], $this->workflow()['permissions']);
    }

    public function testTheMainJobAsksAboutThePushedCommitAndItsTree(): void
    {
        $step = $this->step('main', 'passed');

        self::assertStringContainsString('tree=$(timeout -k 2 "$LOOKUP_TIMEOUT_SECONDS" git rev-parse "$GITHUB_SHA^{tree}") && passed=$(timeout -k 2 "$LOOKUP_TIMEOUT_SECONDS" .github/ci/pr-run-passed.sh "$GITHUB_SHA" "$tree")', $step['run'] ?? '');
    }

    public function testAFailedLookupWarnsAndRunsEveryJob(): void
    {
        [$exit, $printed, $written] = $this->decide("echo 'gh: temporary API outage' >&2; exit 1");

        self::assertSame([0, "full=true\n"], [$exit, $written]);
        self::assertStringContainsString('::warning::The lookup of a passed pull request run', $printed);
    }

    public function testALookupThatStallsIsStoppedAndRunsEveryJob(): void
    {
        [$exit, $printed, $written] = $this->decide('exec sleep 30', '1');

        self::assertSame([0, "full=true\n"], [$exit, $written]);
        self::assertStringContainsString('::warning::The lookup of a passed pull request run', $printed);
    }

    public function testAStalledGitIsStoppedAndRunsEveryJobToo(): void
    {
        [$exit, $printed, $written] = $this->decide('echo 1', '1', 'exec sleep 30');

        self::assertSame([0, "full=true\n"], [$exit, $written]);
        self::assertStringContainsString('::warning::The lookup of a passed pull request run', $printed);
    }

    public function testAStalledGitThatIgnoresTheStopSignalIsKilledAndRunsEveryJob(): void
    {
        [$exit, $printed, $written] = $this->decide('echo 1', '1', "trap '' TERM; exec sleep 30");

        self::assertSame([0, "full=true\n"], [$exit, $written]);
        self::assertStringContainsString('::warning::The lookup of a passed pull request run', $printed);
    }

    public function testAnApiLookupThatIgnoresTheStopSignalIsKilledAndRunsEveryJob(): void
    {
        [$exit, $printed, $written] = $this->decide("trap '' TERM; exec sleep 30", '1');

        self::assertSame([0, "full=true\n"], [$exit, $written]);
        self::assertStringContainsString('::warning::The lookup of a passed pull request run', $printed);
    }

    public function testTheLookupLimitIsSetOnTheStepAndEndsWellBeforeTheJob(): void
    {
        self::assertSame(300, $this->step('main', 'passed')['env']['LOOKUP_TIMEOUT_SECONDS'] ?? null);
        self::assertSame(20, $this->job('main')['timeout-minutes'] ?? null);
    }

    public function testAMatchingRunSkipsTheFullRun(): void
    {
        [$exit, $printed, $written] = $this->decide('case "$*" in */artifacts*) echo main-tested-tree-'.self::TREE.';; *) echo 1;; esac');

        self::assertSame([0, "full=false\n"], [$exit, $written]);
        self::assertStringNotContainsString('::warning::', $printed);
    }

    public function testASkippedPushFillsAndSavesOnlyTheCacheThatIsMissing(): void
    {
        $skipped = "steps.passed.outputs.full == 'false'";
        $noComposer = "steps.composer-cache.outputs.cache-hit != 'true'";
        $eitherMisses = $skipped." && (steps.image-cache.outputs.cache-hit != 'true' || ".$noComposer.')';
        $conditions = [];
        foreach ($this->job('main')['steps'] ?? [] as $step) {
            if (isset($step['name'], $step['if'])) {
                $conditions[$step['name']] = $step['if'];
            }
        }

        self::assertSame([
            'Name the CI image cache' => $skipped,
            'Look up the CI image cache' => $skipped,
            "Restore Composer's cache" => $skipped,
            'Log in to Docker Hub' => $eitherMisses,
            'Build or restore the CI image' => $eitherMisses,
            "Fill Composer's cache" => $skipped.' && '.$noComposer,
            "Save Composer's cache" => $skipped.' && '.$noComposer,
        ], $conditions);
    }

    public function testEachPersistenceEngineRunsInAJobOfItsOwnBehindAStatusCheckOnASucceededChangesJob(): void
    {
        $job = $this->job('persistence-engine');

        self::assertSame(['changes', 'ref'], $job['needs'] ?? null);
        self::assertSame("\${{ !cancelled() && !failure() && needs.changes.result == 'success' && needs.changes.outputs.persistence == 'true' && ".self::GUARD.' }}', $job['if'] ?? null);
        self::assertSame(['fail-fast' => false, 'matrix' => ['include' => self::ENGINE_JOBS]], $job['strategy'] ?? null);
        self::assertSame(['database'], array_keys($job['services'] ?? []));
        self::assertSame('.github/ci/persistence-engines.sh "$ENGINE|$IMAGE|$NETWORK|$URL|$PART"', $this->stepNamed('persistence-engine', "Run the persistence group on the engine's database image")['run'] ?? null);
    }

    // One value serves the matrix because each engine's job counts its own time; an engine that needs another limit changes this test.
    public function testEveryPersistenceEngineJobIsCancelledAfterTwentyMinutes(): void
    {
        $job = $this->job('persistence-engine');

        self::assertSame(['include' => self::ENGINE_JOBS], $job['strategy']['matrix'] ?? null);
        self::assertSame(20, $job['timeout-minutes'] ?? null);
    }

    // The single engine job's if, with the failed main and ref jobs named: failure() would count a failed engine job and skip the required status.
    public function testTheRequiredPersistenceStatusWaitsForEveryEngineAndIsSkippedWhereTheSingleJobWas(): void
    {
        $job = $this->job('persistence');

        self::assertSame(['main', 'changes', 'ref', 'persistence-engine'], $job['needs'] ?? null);
        self::assertSame("\${{ !cancelled() && needs.main.result != 'failure' && needs.ref.result != 'failure' && needs.changes.result == 'success' && ".self::GUARD.' }}', $job['if'] ?? null);
        self::assertSame(['${{ needs.changes.outputs.persistence }}', '${{ needs.persistence-engine.result }}'], array_values($this->step('persistence', 'engines')['env'] ?? []));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function engineResults(): iterable
    {
        yield 'every engine succeeded' => ['true', 'success', 'every engine job succeeded'];
        // fail-fast is off, so one engine failing first leaves the others running to their end; the matrix result is then failure.
        yield 'one engine failed while the others still ran' => ['true', 'failure', '::error::an engine job did not succeed (failure)'];
        yield 'an engine job was cancelled' => ['true', 'cancelled', '::error::an engine job did not succeed (cancelled)'];
        yield 'the engines were needed but never ran' => ['true', 'skipped', '::error::an engine job did not succeed (skipped)'];
        yield 'the change does not touch persistence' => ['false', 'skipped', 'persistence engines not needed'];
        yield 'the changes job gave no answer' => ['', 'skipped', '::error::the changes job gave no answer on persistence ()'];
        // GitHub's == ignores case, so True starts the engines; the step compares exactly and still fails.
        yield 'the changes job gave an unexpected answer' => ['True', 'success', '::error::the changes job gave no answer on persistence (True)'];
    }

    #[DataProvider('engineResults')]
    public function testTheRequiredPersistenceStatusFailsUnlessEveryNeededEngineJobSucceeded(string $needed, string $engines, string $printed): void
    {
        $process = new Process(['bash', '-e', '-c', $this->step('persistence', 'engines')['run'] ?? 'exit 9'], dirname(__DIR__, 2), ['NEEDED' => $needed, 'ENGINES' => $engines, 'PATH' => (string) getenv('PATH')], timeout: 10);

        self::assertSame(str_starts_with($printed, '::error::') ? 1 : 0, $process->run(), $process->getOutput().$process->getErrorOutput());
        self::assertStringContainsString($printed, $process->getOutput());
    }

    public function testEveryOtherJobRunsBehindAStatusCheckUnlessMainSkippedTheFullRun(): void
    {
        foreach (['check', 'journeys', 'changes', 'image'] as $name) {
            $job = $this->job($name);

            self::assertSame(['main', 'ref'], $job['needs'] ?? null, $name);
            self::assertSame("\${{ !cancelled() && needs.main.outputs.full != 'false' && ".self::GUARD.' }}', $job['if'] ?? null, $name);
        }
    }

    // Every part has its job here: a part without one would leave its gates out unnoticed. The SQLite tests pin the part that runs this test.
    public function testTheGatesRunInThreePartsThatAllEnd(): void
    {
        $job = $this->job('check');

        self::assertSame('${{ matrix.part }}', $job['name'] ?? null);
        self::assertSame(['fail-fast' => false, 'matrix' => ['part' => ['check', 'static', 'gate-tests']]], $job['strategy'] ?? null);
    }

    public function testAPullRequestRunIntoMainRecordsTheTreeOfTheMergeItTestedOnlyWhenEveryPartPassed(): void
    {
        $job = $this->job('tested-tree');
        $steps = $job['steps'] ?? [];
        $record = $this->step('tested-tree', 'tested-tree');
        $upload = $steps[count($steps) - 1];

        self::assertSame('check', $job['needs'] ?? null);
        self::assertSame("\${{ !cancelled() && needs.check.result == 'success' && ".self::INTO_MAIN.' }}', $job['if'] ?? null);
        self::assertSame(['persist-credentials' => false], $steps[0]['with'] ?? null);
        self::assertStringContainsString('git rev-parse "$GITHUB_SHA^{tree}"', $record['run'] ?? '');
        self::assertSame("steps.tested-tree.outputs.tree != ''", $upload['if'] ?? null);
        self::assertMatchesRegularExpression('/^actions\/upload-artifact@[0-9a-f]{40}$/', $upload['uses'] ?? '');
        self::assertSame('main-tested-tree-${{ steps.tested-tree.outputs.tree }}', $upload['with']['name'] ?? null);
        self::assertTrue($upload['with']['overwrite'] ?? null);
    }

    #[TestWith(['main', "tree=01234\n"])]
    #[TestWith(['MAIN', ''])]
    public function testOnlyTheExactNameOfMainRecordsATestedTree(string $base, string $written): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('output', '');

        new Process(['bash', '-e', '-c', 'git() { echo 01234; }; '.($this->step('tested-tree', 'tested-tree')['run'] ?? 'exit 9')], $sandbox->root, ['GITHUB_BASE_REF' => $base, 'GITHUB_SHA' => 'abcdef', 'GITHUB_OUTPUT' => $sandbox->root.'/output', 'RUNNER_TEMP' => $sandbox->root])->mustRun();

        self::assertStringEqualsFile($sandbox->root.'/output', $written);
    }

    /**
     * @return array{int, string, string}
     */
    private function decide(string $gh, string $limit = '300', string $git = 'echo '.self::TREE): array
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/gh', "#!/bin/sh\n".$gh."\n");
        $sandbox->write('bin/git', "#!/bin/sh\n".$git."\n");
        $sandbox->write('output', '');
        chmod($sandbox->root.'/bin/gh', 0o755);
        chmod($sandbox->root.'/bin/git', 0o755);
        $process = new Process(['bash', '-e', '-c', $this->step('main', 'passed')['run'] ?? 'exit 9'], dirname(__DIR__, 2), [
            'PATH' => $sandbox->root.'/bin:'.getenv('PATH'),
            'GITHUB_SHA' => 'abcdef',
            'GITHUB_REPOSITORY' => 'example/intakt',
            'GITHUB_OUTPUT' => $sandbox->root.'/output',
            'LOOKUP_TIMEOUT_SECONDS' => $limit,
        ], timeout: 10);
        $exit = $process->run();

        return [$exit, $process->getOutput(), (string) file_get_contents($sandbox->root.'/output')];
    }

    /**
     * @return Step
     */
    private function step(string $job, string $id): array
    {
        foreach ($this->job($job)['steps'] ?? [] as $step) {
            if ($id === ($step['id'] ?? null)) {
                return $step;
            }
        }

        self::fail(sprintf('The %s job has no step %s.', $job, $id));
    }

    /**
     * @return Step
     */
    private function stepNamed(string $job, string $name): array
    {
        foreach ($this->job($job)['steps'] ?? [] as $step) {
            if ($name === ($step['name'] ?? null)) {
                return $step;
            }
        }

        self::fail(sprintf('The %s job has no step named %s.', $job, $name));
    }

    /**
     * @return Job
     */
    private function job(string $name): array
    {
        $jobs = $this->workflow()['jobs'];
        self::assertArrayHasKey($name, $jobs, sprintf('ci.yml has no %s job.', $name));

        return $jobs[$name];
    }

    /**
     * @return WorkflowFile
     */
    private function workflow(): array
    {
        /** @var WorkflowFile $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow;
    }
}
