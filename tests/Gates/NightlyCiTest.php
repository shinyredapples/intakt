<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-type Step array{id?: string, run?: string, env?: array<string, string>}
 * @phpstan-type Job array{'runs-on'?: string, permissions?: array<string, string>, needs?: string|list<string>, if?: string, concurrency?: array{group?: string, 'cancel-in-progress'?: bool}, steps?: list<Step>}
 * @phpstan-type WorkflowFile array{on: array<string, mixed>, concurrency: array{group: string, 'cancel-in-progress': bool|string}, permissions: array<string, string>, jobs: array<string, Job>}
 */
// The nightly and on-demand full run of ci.yml on main and the nightly run's failure issue; the steps run from the workflow file itself, so a test cannot pass on a copy that drifted.
#[CoversNothing]
final class NightlyCiTest extends SandboxTestCase
{
    private const string WORKFLOW = __DIR__.'/../../.github/workflows/ci.yml';

    private const string SCRIPT = __DIR__.'/../../.github/ci/nightly-failed-issue.sh';

    // A fake git for the decision steps: only the first parent answers, so a step that asks about a merge base fails.
    private const string FAKE_GIT = <<<'SH'
        #!/bin/sh
        if [ "$1 $2" = 'rev-parse HEAD~1' ]; then echo parent; exit 0; fi
        exit 2
        SH;

    // A fake gh, so no test needs GitHub: the issues call answers from issues.json through --jq, the issue commands write what they were asked to calls.
    private const string FAKE_GH = <<<'SH'
        #!/bin/sh
        set -eu
        : > gh-called
        if [ -e fail ]; then echo 'gh: Bad credentials (HTTP 401)' >&2; exit 1; fi
        case "$1 $2" in
          'api --paginate')
            [ "$3" = 'repos/example/intakt/issues?state=open&per_page=100' ] || exit 3
            jq -r "$5" issues.json ;;
          'issue comment') echo "comment $3 $5 $7" >> calls ;;
          'issue create') echo "create $6 / $8" >> calls ;;
          *) exit 3 ;;
        esac
        SH;

    private const string RUN = 'https://github.com/example/intakt/actions/runs/9';

    public function testTheWorkflowAddsANightlyScheduleAndARunOnDemand(): void
    {
        $workflow = $this->workflow();

        self::assertSame(['pull_request', 'push', 'schedule', 'workflow_dispatch'], array_keys($workflow['on']));
        self::assertSame(['branches' => ['main']], $workflow['on']['push']);
        self::assertSame([['cron' => '43 3 * * *']], $workflow['on']['schedule']);
        self::assertNull($workflow['on']['workflow_dispatch']);
    }

    public function testANightlyRunHasAFixedGroupAndEachManualRunItsOwn(): void
    {
        // GitHub compares group names without regard to case, so the groups are compared in lower case.
        $nightly = $this->group('schedule', 'refs/heads/main', '7');

        self::assertSame('ci-refs/heads/main', $this->group('push', 'refs/heads/main', '7'));
        self::assertSame('ci-refs/pull/5/merge', $this->group('pull_request', 'refs/pull/5/merge', '7'));
        self::assertNotSame($nightly, $this->group('push', 'refs/heads/main', '8'));
        self::assertNotSame($nightly, $this->group('workflow_dispatch', 'refs/heads/main', '8'));
        self::assertNotSame($nightly, $this->group('workflow_dispatch', 'refs/heads/Main', '8'));
        self::assertNotSame($this->group('workflow_dispatch', 'refs/heads/main', '8'), $this->group('workflow_dispatch', 'refs/heads/MAIN', '9'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function eventsThatCancelTheRunTheyReplace(): iterable
    {
        yield 'a nightly run' => ['schedule', false];
        yield 'a run on demand' => ['workflow_dispatch', true];
        yield 'a push' => ['push', true];
        yield 'a pull request' => ['pull_request', true];
    }

    // A re-run of an older nightly run that cancelled the current one after a failed check would keep its failure from being reported.
    #[DataProvider('eventsThatCancelTheRunTheyReplace')]
    public function testOnlyANightlyRunLetsTheRunningOneOfItsGroupFinish(string $event, bool $cancels): void
    {
        $setting = $this->workflow()['concurrency']['cancel-in-progress'];

        self::assertSame($cancels, $this->holds(is_bool($setting) ? var_export($setting, true) : $setting, ["github.event_name != 'schedule'" => 'schedule' === $event ? 'false' : 'true']));
        self::assertSame("\${{ github.event_name != 'schedule' }}", $setting);
    }

    public function testTheRefJobComparesTheRefExactlyAndFailsOffMainWithoutATokenOrACheckout(): void
    {
        $job = $this->workflow()['jobs']['ref'];

        self::assertSame("github.event_name == 'schedule' || github.event_name == 'workflow_dispatch'", $job['if'] ?? null);
        self::assertSame('ubuntu-24.04', $job['runs-on'] ?? null);
        self::assertSame([], $job['permissions'] ?? null);
        self::assertCount(1, $job['steps'] ?? []);
        self::assertSame(['main=true', 0], $this->refResult('refs/heads/main'));

        foreach (['refs/heads/Main', 'refs/heads/MAIN', 'refs/heads/topic', 'refs/tags/main', 'refs/heads/main2'] as $ref) {
            // A run that checked nothing must not end green, because whoever reads runs by head commit would take it for a passed check.
            self::assertSame(['main=false', 1], $this->refResult($ref), $ref);
        }
    }

    public function testOnlyTheNightlyFailedJobMayWriteIssues(): void
    {
        $workflow = $this->workflow();
        $writers = array_keys(array_filter(
            $workflow['jobs'],
            static fn (array $job): bool => 'write' === ($job['permissions']['issues'] ?? null),
        ));

        self::assertSame(['contents' => 'read'], $workflow['permissions']);
        self::assertSame(['nightly-failed'], $writers);
        self::assertSame(['contents' => 'read', 'issues' => 'write'], $workflow['jobs']['nightly-failed']['permissions'] ?? null);
    }

    public function testTheIssueOpensOnlyAfterAFailedNightlyRun(): void
    {
        $job = $this->workflow()['jobs']['nightly-failed'];

        self::assertSame(['ref', 'check', 'journeys', 'changes', 'persistence', 'image'], $job['needs'] ?? null);
        self::assertSame("\${{ !cancelled() && failure() && github.event_name == 'schedule' && needs.ref.outputs.main != 'false' }}", $job['if'] ?? null);
        self::assertSame('.github/ci/nightly-failed-issue.sh "$RUN_LINK"', $job['steps'][1]['run'] ?? null);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function runsWithoutARefOutput(): iterable
    {
        yield 'the nightly run' => ['schedule', true];
        yield 'a run on demand' => ['workflow_dispatch', false];
        yield 'a push' => ['push', false];
        yield 'a pull request' => ['pull_request', false];
    }

    // A ref job that fails before it writes its output must not silence the nightly report; a run on demand never reports, because it shows its result to the person who started it and would take the one waiting place of a nightly report.
    #[DataProvider('runsWithoutARefOutput')]
    public function testWithoutARefOutputOnlyTheNightlyRunReports(string $event, bool $reports): void
    {
        $condition = $this->workflow()['jobs']['nightly-failed']['if'] ?? '';
        $atoms = [
            'cancelled()' => 'false',
            "github.event_name == 'schedule'" => 'schedule' === $event ? 'true' : 'false',
            "needs.ref.outputs.main != 'false'" => 'true',
        ];

        self::assertSame($reports, $this->holds($condition, ['failure()' => 'true'] + $atoms));
        self::assertFalse($this->holds($condition, ['failure()' => 'false'] + $atoms));
    }

    // Evaluated with both true because Actions evaluates the condition again on a cancel, and failure() stays true after a job that failed before it.
    public function testACancelledNightlyRunDoesNotReportAFailureFromBeforeTheCancel(): void
    {
        $condition = $this->workflow()['jobs']['nightly-failed']['if'] ?? '';
        $atoms = [
            'failure()' => 'true',
            "github.event_name == 'schedule'" => 'true',
            "needs.ref.outputs.main != 'false'" => 'true',
        ];

        self::assertFalse($this->holds($condition, ['cancelled()' => 'true'] + $atoms));
        self::assertTrue($this->holds($condition, ['cancelled()' => 'false'] + $atoms));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function nightlyRefOutputs(): iterable
    {
        yield 'main' => ['main=true', true];
        yield 'a ref job that failed before its output' => ['', true];
        yield 'a default branch that is not main' => ['main=false', false];
    }

    // Judged by the ref output because a copy whose default branch is not main fails its ref job every night, and no check ran on a main that could have failed.
    #[DataProvider('nightlyRefOutputs')]
    public function testANightlyRunThatTheRefJobRejectedReportsNothing(string $output, bool $reports): void
    {
        self::assertSame($reports, $this->holds($this->workflow()['jobs']['nightly-failed']['if'] ?? '', [
            'cancelled()' => 'false',
            'failure()' => 'true',
            "github.event_name == 'schedule'" => 'true',
            "needs.ref.outputs.main != 'false'" => 'main=false' === $output ? 'false' : 'true',
        ]));
    }

    // A re-run of a nightly run can overlap a newer one, so without one fixed reporter group that never cancels both could open an issue.
    public function testTheReportersOfOverlappingRunsTakeTurns(): void
    {
        $job = $this->workflow()['jobs']['nightly-failed'];

        self::assertSame(['group' => 'nightly-failed-issue', 'cancel-in-progress' => false], $job['concurrency'] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function fullRunEvents(): iterable
    {
        yield 'the nightly schedule' => ['schedule'];
        yield 'a run on demand' => ['workflow_dispatch'];
        yield 'a push to main' => ['push'];
    }

    #[DataProvider('fullRunEvents')]
    public function testEveryRunOutsideAPullRequestRunsTheJourneysTheEnginesAndTheUpgradeCheck(string $event): void
    {
        self::assertSame("needed=yes\n", $this->decide('journeys', 'journeys', $event));
        self::assertSame("persistence=true\n", $this->decide('changes', 'paths', $event));
        self::assertSame("base=parent\nneeded=yes\nimage=yes\n", $this->decide('image', 'upgrade', $event));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function runRefs(): iterable
    {
        yield 'the nightly run on main' => ['schedule', 'refs/heads/main', true];
        yield 'a run on demand on main' => ['workflow_dispatch', 'refs/heads/main', true];
        // Actions compares strings without regard to case, so only the ref job tells these from main.
        yield 'a run on demand on a case variant of main' => ['workflow_dispatch', 'refs/heads/Main', false];
        yield 'a run on demand on an upper-case main' => ['workflow_dispatch', 'refs/heads/MAIN', false];
        yield 'a run on demand on a topic branch' => ['workflow_dispatch', 'refs/heads/topic', false];
        yield 'a run on demand on a tag' => ['workflow_dispatch', 'refs/tags/main', false];
        // Branch protection has no atom because the push guard must not depend on it (an unprotected main would skip every job).
        yield 'a push to main' => ['push', 'refs/heads/main', true];
    }

    #[DataProvider('runRefs')]
    public function testOutsideAPullRequestTheFullRunJobsStartOnMainOnly(string $event, string $ref, bool $runs): void
    {
        $scheduled = in_array($event, ['schedule', 'workflow_dispatch'], true);
        $atoms = [
            'cancelled()' => 'false',
            'failure()' => 'false',
            "needs.main.outputs.full != 'false'" => 'true',
            "needs.changes.result == 'success'" => 'true',
            "needs.changes.outputs.persistence == 'true'" => 'true',
            "needs.main.result != 'failure'" => 'true',
            "needs.ref.result != 'failure'" => 'true',
            'github.event.pull_request.head.repo.full_name == github.repository' => 'false',
            "github.event_name == 'schedule'" => 'schedule' === $event ? 'true' : 'false',
            "github.event_name == 'push'" => 'push' === $event ? 'true' : 'false',
            "github.ref == 'refs/heads/main'" => 0 === strcasecmp('refs/heads/main', $ref) ? 'true' : 'false',
            // False outside the nightly and manual runs because pull requests and pushes skip the ref job, so its output is empty.
            "needs.ref.outputs.main == 'true'" => $scheduled && ['main=true', 0] === $this->refResult($ref) ? 'true' : 'false',
            "needs.ref.outputs.main != 'false'" => $scheduled && ['main=false', 1] === $this->refResult($ref) ? 'false' : 'true',
        ];
        $jobs = $this->workflow()['jobs'];

        foreach (['check', 'journeys', 'changes', 'persistence-engine', 'persistence', 'image'] as $name) {
            self::assertSame($runs, $this->holds($jobs[$name]['if'] ?? '', $atoms), $name);
        }

        self::assertSame('schedule' === $event, $this->holds($jobs['nightly-failed']['if'] ?? '', ['failure()' => 'true'] + $atoms), 'nightly-failed');
    }

    public function testAFailedRunOpensTheIssueWhenNoneIsOpen(): void
    {
        $sandbox = $this->sandboxWithIssues([
            ['number' => 3, 'title' => 'Nightly CI failed on main', 'pull_request' => ['url' => 'x']],
            ['number' => 4, 'title' => 'Nightly CI failed on main, again'],
        ]);

        $result = $this->report($sandbox, self::RUN);

        self::assertTrue($result->succeeded(), $result->errors);
        self::assertSame('create Nightly CI failed on main / The nightly full run of ci.yml on main failed: '.self::RUN."\n", file_get_contents($sandbox->root.'/calls'));
    }

    public function testAFailedRunCommentsOnTheFirstOpenIssueOnly(): void
    {
        $sandbox = $this->sandboxWithIssues([
            ['number' => 4, 'title' => 'Other'],
            ['number' => 5, 'title' => 'Nightly CI failed on main'],
            ['number' => 6, 'title' => 'Nightly CI failed on main'],
        ]);

        $result = $this->report($sandbox, self::RUN);

        self::assertTrue($result->succeeded(), $result->errors);
        self::assertSame('comment 5 example/intakt The nightly full run of ci.yml on main failed: '.self::RUN."\n", file_get_contents($sandbox->root.'/calls'));
    }

    /** @return iterable<string, array{string}> */
    public static function refsOffMain(): iterable
    {
        yield 'another default branch' => ['refs/heads/trunk'];
        yield 'a case variant of main' => ['refs/heads/Main'];
        yield 'a tag' => ['refs/tags/main'];
    }

    // Without a ref output the job's condition holds on any default branch, so the script tells main apart itself.
    #[DataProvider('refsOffMain')]
    public function testAFailedRunOffMainWarnsAndCallsNoGh(string $ref): void
    {
        $sandbox = $this->sandboxWithIssues([]);

        $result = $this->report($sandbox, self::RUN, $ref);

        self::assertSame(0, $result->exitCode, $result->errors);
        self::assertSame("::warning::The failed run was not on refs/heads/main, so it opens no issue.\n", $result->output);
        self::assertFileDoesNotExist($sandbox->root.'/gh-called');
    }

    public function testAFailedRunOnMainCallsGh(): void
    {
        $sandbox = $this->sandboxWithIssues([]);

        $this->report($sandbox, self::RUN);

        self::assertFileExists($sandbox->root.'/gh-called');
    }

    public function testAFailingIssuesCallFailsTheJobAndWritesNothing(): void
    {
        $sandbox = $this->sandboxWithIssues([]);
        $sandbox->write('fail', '');

        $result = $this->report($sandbox, self::RUN);

        self::assertFalse($result->succeeded());
        self::assertFileDoesNotExist($sandbox->root.'/calls');
    }

    public function testAMissingRunLinkIsAUsageError(): void
    {
        $sandbox = $this->sandboxWithIssues([]);

        $result = $this->report($sandbox, '');

        self::assertSame(2, $result->exitCode);
        self::assertFileDoesNotExist($sandbox->root.'/calls');
    }

    // Read from the workflow file so a test cannot pass on a copy that drifted; lower case because GitHub ignores case in group names.
    private function group(string $event, string $ref, string $runId): string
    {
        $expression = $this->workflow()['concurrency']['group'];
        $matched = preg_match("/\\A\\$\\{\\{ github\\.event_name == 'schedule' && '([^']+)' \\|\\| github\\.event_name == 'workflow_dispatch' && format\\('([^']+)', github\\.run_id\\) \\|\\| format\\('([^']+)', github\\.ref\\) \\}\\}\\z/", $expression, $parts);
        self::assertSame(1, $matched, $expression);

        return strtolower(match ($event) {
            'schedule' => $parts[1],
            'workflow_dispatch' => str_replace('{0}', $runId, $parts[2]),
            default => str_replace('{0}', $ref, $parts[3]),
        });
    }

    /** @return array{string, int} */
    private function refResult(string $ref): array
    {
        $steps = $this->workflow()['jobs']['ref']['steps'] ?? [];
        $sandbox = $this->emptySandbox();

        $result = $sandbox->runScript('set -e; '.($steps[0]['run'] ?? ''), ['GITHUB_REF' => $ref, 'GITHUB_OUTPUT' => $sandbox->root.'/output']);

        self::assertSame(0 !== $result->exitCode, str_contains($result->output, '::error::'), $result->output);

        return [trim((string) file_get_contents($sandbox->root.'/output')), $result->exitCode];
    }

    private function decide(string $job, string $id, string $event): string
    {
        $steps = array_values(array_filter($this->workflow()['jobs'][$job]['steps'] ?? [], static fn (array $step): bool => $id === ($step['id'] ?? null)));
        self::assertCount(1, $steps);
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/git', self::FAKE_GIT);

        $result = $sandbox->runScript(
            'chmod +x bin/git; PATH="$PWD/bin:$PATH"; '.($steps[0]['run'] ?? ''),
            ['EVENT' => $event, 'BASE_REF' => '', 'HEAD_SHA' => '', 'GITHUB_OUTPUT' => $sandbox->root.'/output'],
        );

        self::assertTrue($result->succeeded(), $result->errors);

        return (string) file_get_contents($sandbox->root.'/output');
    }

    /** @param array<string, string> $atoms */
    private function holds(string $condition, array $atoms): bool
    {
        $expression = (string) preg_replace('/\s+/', ' ', strtr(trim($condition, '${} '), $atoms));
        self::assertMatchesRegularExpression('/\A(?:true|false|!|\(|\)|&&|\|\|| )+\z/', $expression, $condition);
        // Applied in this order because GitHub binds ! before && before ||, so an || waits while an && touches either side.
        $reductions = [
            '/!true/' => 'false',
            '/!false/' => 'true',
            '/\((true|false)\)/' => '$1',
            '/true && (true|false)/' => '$1',
            '/false && (?:true|false)/' => 'false',
            '/(?<!&& )true \|\| (?:true|false)(?! &&)/' => 'true',
            '/(?<!&& )false \|\| (true|false)(?! &&)/' => '$1',
        ];
        do {
            $before = $expression;
            $expression = (string) preg_replace(array_keys($reductions), array_values($reductions), $expression);
        } while ($expression !== $before);
        self::assertContains($expression, ['true', 'false'], $condition);

        return 'true' === $expression;
    }

    /** @param list<array<string, mixed>> $issues */
    private function sandboxWithIssues(array $issues): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/gh', self::FAKE_GH);
        $sandbox->write('issues.json', json_encode($issues, JSON_THROW_ON_ERROR));

        return $sandbox;
    }

    private function report(Sandbox $sandbox, string $runLink, string $ref = 'refs/heads/main'): ProcessResult
    {
        return $sandbox->runScript(
            'chmod +x bin/gh; PATH="$PWD/bin:$PATH"; sh '.escapeshellarg(self::SCRIPT).' '.escapeshellarg($runLink),
            ['GITHUB_REPOSITORY' => 'example/intakt', 'GITHUB_REF' => $ref],
        );
    }

    /** @return WorkflowFile */
    private function workflow(): array
    {
        /** @var WorkflowFile $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow;
    }
}
