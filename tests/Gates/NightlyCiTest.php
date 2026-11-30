<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-type Step array{id?: string, run?: string, env?: array<string, string>}
 * @phpstan-type Job array{permissions?: array<string, string>, needs?: string|list<string>, if?: string, concurrency?: array{group?: string, 'cancel-in-progress'?: bool}, steps?: list<Step>}
 * @phpstan-type WorkflowFile array{on: array<string, mixed>, concurrency: array{group: string}, permissions: array<string, string>, jobs: array<string, Job>}
 */
// The nightly and on-demand full run of ci.yml on main and its failure issue; the steps run from the workflow file itself, so a test cannot pass on a copy that drifted.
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

    public function testTheRefJobComparesTheRefExactlyWithoutATokenOrACheckout(): void
    {
        $job = $this->workflow()['jobs']['ref'];

        self::assertSame("github.event_name == 'schedule' || github.event_name == 'workflow_dispatch'", $job['if'] ?? null);
        self::assertSame([], $job['permissions'] ?? null);
        self::assertCount(1, $job['steps'] ?? []);
        self::assertSame('true', $this->refOutput('refs/heads/main'));

        foreach (['refs/heads/Main', 'refs/heads/MAIN', 'refs/heads/topic', 'refs/tags/main', 'refs/heads/main2'] as $ref) {
            self::assertSame('false', $this->refOutput($ref), $ref);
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

    public function testTheIssueOpensOnlyAfterAFailedNightlyOrOnDemandRunOnMain(): void
    {
        $job = $this->workflow()['jobs']['nightly-failed'];

        self::assertSame(['ref', 'check', 'journeys', 'changes', 'persistence', 'image'], $job['needs'] ?? null);
        self::assertSame("failure() && (needs.ref.outputs.main == 'true' || needs.ref.result == 'failure')", $job['if'] ?? null);
        self::assertSame('[ "$GITHUB_REF" != refs/heads/main ] || .github/ci/nightly-failed-issue.sh "$RUN_LINK"', $job['steps'][1]['run'] ?? null);
    }

    // A ref job that fails before it writes its output must not silence the report; the reporter then compares the ref itself.
    public function testAFailedRefJobStillReportsOnMainOnly(): void
    {
        $job = $this->workflow()['jobs']['nightly-failed'];
        $atoms = ['failure()' => 'true', "needs.ref.outputs.main == 'true'" => 'false', "needs.ref.result == 'failure'" => 'true'];

        self::assertTrue($this->holds($job['if'] ?? '', $atoms));
        self::assertTrue($this->reports($job['steps'][1]['run'] ?? '', 'refs/heads/main'));

        foreach (['refs/heads/Main', 'refs/heads/MAIN', 'refs/heads/topic', 'refs/tags/main', 'refs/heads/main2'] as $ref) {
            self::assertFalse($this->reports($job['steps'][1]['run'] ?? '', $ref), $ref);
        }
    }

    // Nightly and manual runs have separate run groups, so without one fixed reporter group that never cancels two failed runs could each open an issue.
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
            'github.event.pull_request.head.repo.full_name == github.repository' => 'false',
            "github.event_name == 'push'" => 'push' === $event ? 'true' : 'false',
            "github.ref == 'refs/heads/main'" => 0 === strcasecmp('refs/heads/main', $ref) ? 'true' : 'false',
            // False outside the nightly and manual runs because pull requests and pushes skip the ref job, so its output is empty.
            "needs.ref.outputs.main == 'true'" => $scheduled && 'true' === $this->refOutput($ref) ? 'true' : 'false',
            "needs.ref.result == 'failure'" => 'false',
        ];
        $jobs = $this->workflow()['jobs'];

        foreach (['check', 'journeys', 'changes', 'persistence', 'image'] as $name) {
            self::assertSame($runs, $this->holds($jobs[$name]['if'] ?? '', $atoms), $name);
        }

        self::assertSame($runs && $scheduled, $this->holds($jobs['nightly-failed']['if'] ?? '', ['failure()' => 'true'] + $atoms), 'nightly-failed');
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

    public function testAFailedRunCommentsOnTheOpenIssue(): void
    {
        $sandbox = $this->sandboxWithIssues([['number' => 4, 'title' => 'Other'], ['number' => 5, 'title' => 'Nightly CI failed on main']]);

        $result = $this->report($sandbox, self::RUN);

        self::assertTrue($result->succeeded(), $result->errors);
        self::assertSame('comment 5 example/intakt The nightly full run of ci.yml on main failed: '.self::RUN."\n", file_get_contents($sandbox->root.'/calls'));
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

    private function refOutput(string $ref): string
    {
        $steps = $this->workflow()['jobs']['ref']['steps'] ?? [];
        $sandbox = $this->emptySandbox();

        $result = $sandbox->runScript($steps[0]['run'] ?? '', ['GITHUB_REF' => $ref, 'GITHUB_OUTPUT' => $sandbox->root.'/output']);

        self::assertTrue($result->succeeded(), $result->errors);
        self::assertMatchesRegularExpression('/\\Amain=(?:true|false)\\n\\z/', (string) file_get_contents($sandbox->root.'/output'));

        return substr(trim((string) file_get_contents($sandbox->root.'/output')), 5);
    }

    private function reports(string $run, string $ref): bool
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('.github/ci/nightly-failed-issue.sh', "#!/bin/sh\necho \"$1\" > reported\n");

        $result = $sandbox->runScript('chmod +x .github/ci/nightly-failed-issue.sh; '.$run, ['GITHUB_REF' => $ref, 'RUN_LINK' => self::RUN]);

        self::assertTrue($result->succeeded(), $result->errors);
        if (!file_exists($sandbox->root.'/reported')) {
            return false;
        }
        self::assertSame(self::RUN."\n", file_get_contents($sandbox->root.'/reported'));

        return true;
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

    private function report(Sandbox $sandbox, string $runLink): ProcessResult
    {
        return $sandbox->runScript(
            'chmod +x bin/gh; PATH="$PWD/bin:$PATH"; sh '.escapeshellarg(self::SCRIPT).' '.escapeshellarg($runLink),
            ['GITHUB_REPOSITORY' => 'example/intakt'],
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
