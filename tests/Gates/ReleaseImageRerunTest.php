<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/** @phpstan-type RerunWorkflow array{on: mixed, permissions: mixed, jobs: array{rerun: array{if: string, permissions: mixed, steps: list<array{env: mixed, run: string}>}}} */
#[CoversNothing]
final class ReleaseImageRerunTest extends SandboxTestCase
{
    public function testItStartsWhenAReleaseImageRunCompletesAndMayOnlyWriteActions(): void
    {
        $workflow = $this->workflow();

        self::assertSame(['workflow_run' => ['workflows' => ['release-image'], 'types' => ['completed']]], $workflow['on']);
        self::assertSame([], $workflow['permissions']);
        self::assertSame(['actions' => 'write'], $workflow['jobs']['rerun']['permissions']);
    }

    public function testItsOneJobOnlyRunsAScriptSoNoCodeIsCheckedOut(): void
    {
        $jobs = $this->workflow()['jobs'];
        $steps = $jobs['rerun']['steps'];

        self::assertSame(['rerun'], array_keys($jobs));
        self::assertSame([['name', 'env', 'run']], array_map(array_keys(...), $steps));
        self::assertSame([
            'GH_TOKEN' => '${{ github.token }}',
            'RUN_ID' => '${{ github.event.workflow_run.id }}',
            'TAG' => '${{ github.event.workflow_run.head_branch }}',
        ], $steps[0]['env']);
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('completedRuns')]
    public function testOnlyAFailedRunOfATagPushedToThisRepositoryStartsTheJob(array $change, string $starts): void
    {
        $run = [...['conclusion' => 'failure', 'event' => 'push', 'head_branch' => 'v0.5.26', 'head_repository' => ['full_name' => 'example/intakt']], ...$change];
        // jq reads the workflow's own condition, because a copy of it could drift.
        $condition = strtr($this->workflow()['jobs']['rerun']['if'], ['&&' => 'and', "'" => '"', 'github.' => '.github.', ', ' => ' | ']);
        $condition = (string) preg_replace('/startsWith\((\S+) \| (\S+)\)/', '(\1 | startswith(\2))', $condition);

        $jq = new Process(['jq', $condition], null, null, json_encode(['github' => ['repository' => 'example/intakt', 'event' => ['workflow_run' => $run]]], JSON_THROW_ON_ERROR));

        self::assertSame($starts, trim($jq->mustRun()->getOutput()));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function completedRuns(): iterable
    {
        yield 'a failed run of a pushed release tag' => [[], 'true'];
        yield 'a cancelled run' => [['conclusion' => 'cancelled'], 'false'];
        yield 'a successful run' => [['conclusion' => 'success'], 'false'];
        yield 'a run started by hand' => [['event' => 'workflow_dispatch'], 'false'];
        yield 'a run of a pull request' => [['event' => 'pull_request'], 'false'];
        yield 'a run from a fork' => [['head_repository' => ['full_name' => 'fork/intakt']], 'false'];
        yield 'a run of another ref' => [['head_branch' => 'main'], 'false'];
    }

    #[DataProvider('currentRuns')]
    public function testTheRunAsItIsNowDecidesWhateverTheEventSaid(string $run, string $log): void
    {
        $result = $this->rerun($run, 'exit 0');

        self::assertTrue($result->succeeded(), $result->errors);
        self::assertSame("release-image run 7 of v0.5.26, conclusion and attempt (of 3): $log\n", $result->output);
    }

    /** @return iterable<string, array{string, string}> */
    public static function currentRuns(): iterable
    {
        $rerun = 'gh run rerun 7 --failed --repo example/intakt';
        $changed = 'The run is no longer a failed one: nothing to rerun.';
        yield 'failed once' => ['{"conclusion":"failure","run_attempt":1}', "failure 1\n$rerun"];
        yield 'failed twice' => ['{"conclusion":"failure","run_attempt":2}', "failure 2\n$rerun"];
        yield 'failed three times' => ['{"conclusion":"failure","run_attempt":3}', "failure 3\nNo attempt is left: the run stays red."];
        yield 'cancelled since the event' => ['{"conclusion":"cancelled","run_attempt":2}', "cancelled 2\n$changed"];
        yield 'running again since the event' => ['{"conclusion":null,"run_attempt":2}', "null 2\n$changed"];
    }

    public function testARefusedRerunFailsTheJob(): void
    {
        self::assertFalse($this->rerun('{"conclusion":"failure","run_attempt":1}', 'exit 1')->succeeded());
    }

    public function testARunThatCannotBeReadFailsTheJob(): void
    {
        self::assertFalse($this->rerun('no JSON', 'exit 0')->succeeded());
    }

    private function rerun(string $run, string $answer): ProcessResult
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('repos/example/intakt/actions/runs/7', $run);
        $sandbox->write('bin/gh', "#!/bin/sh\n[ \"\$1\" != api ] || exec jq -r \"\$4\" \"\$2\"\necho \"gh \$*\"\n$answer\n");

        return $sandbox->runScript(
            "chmod +x bin/gh; PATH=\$PWD/bin:\$PATH; set -e\n".$this->workflow()['jobs']['rerun']['steps'][0]['run'],
            ['RUN_ID' => '7', 'TAG' => 'v0.5.26', 'GITHUB_REPOSITORY' => 'example/intakt'],
        );
    }

    /** @return RerunWorkflow */
    private function workflow(): array
    {
        /** @var RerunWorkflow $workflow */
        $workflow = Yaml::parseFile(__DIR__.'/../../.github/workflows/release-image-rerun.yml');

        return $workflow;
    }
}
