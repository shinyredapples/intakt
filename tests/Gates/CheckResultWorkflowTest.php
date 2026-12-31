<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

#[CoversNothing]
final class CheckResultWorkflowTest extends SandboxTestCase
{
    private const string SHA = '0123456789abcdef0123456789abcdef01234567';

    public function testOnlyAFailedPullRequestRunStartsAJobThatOnlyReadsMain(): void
    {
        $workflow = $this->file('check-result');

        self::assertStringContainsString("permissions: {}\njobs:\n  publish:\n    if: github.event.workflow_run.event == 'pull_request' && github.event.workflow_run.conclusion == 'failure'\n", $workflow);
        self::assertStringContainsString("    permissions:\n      actions: read\n      contents: read\n    steps:\n      - uses: actions/checkout@", $workflow);
        self::assertStringContainsString("          ref: \${{ github.event.repository.default_branch }}\n          persist-credentials: false\n", $workflow);
        self::assertSame([2, 1, 0], [substr_count($workflow, 'permissions:'), substr_count($workflow, 'actions/checkout@'), substr_count($workflow, 'secrets.')]);
    }

    public function testCiUploadsEachPartsRawReportByHeadAndAttempt(): void
    {
        self::assertStringContainsString("report\n        if: failure() && github.event_name == 'pull_request'\n", $this->file('ci'));
        self::assertStringContainsString("name: check-raw-\${{ github.event.pull_request.head.sha }}-\${{ github.run_attempt }}\${{ matrix.part != 'check' && format('-{0}', matrix.part) || '' }}\n", $this->file('ci'));
        self::assertStringContainsString('--volume "$check_result:/check-result" --env INTAKT_CHECK_RESULT=/check-result/raw.json', $this->file('ci'));
    }

    /**
     * @param array<string, string>     $uploads
     * @param array{list<string>, bool} $expected
     */
    #[DataProvider('uploadsOfARun')]
    public function testTheResultJoinsTheReportsOfTheFailedPartsOfItsOwnAttempt(string $parts, array $uploads, array $expected): void
    {
        $sandbox = $this->emptySandbox();
        foreach ($uploads as $name => $gate) {
            $sandbox->write('uploads/'.str_replace('SHA', self::SHA, $name).'/raw.json', '{"failed":["'.$gate.'"],"tests":[]}');
        }
        if (str_contains(implode('', $uploads), 'dashes')) {
            $sandbox->write('uploads/check-raw-'.self::SHA.'-1/broken', '');
        }
        // Because the test has no GitHub: the fake finds an upload by its exact name, as gh does, and fails when there is none.
        $sandbox->write('bin/gh', "#!/bin/sh\n[ \"$1 $2 $3 $4 $6\" = 'run download 7 --name --dir' ] || exit 9\nmkdir -p \"$7\" && cp \"\$UPLOADS/$5/raw.json\" \"$7/raw.json\" && ! [ -e \"\$UPLOADS/$5/broken\" ]\n");
        chmod($sandbox->root.'/bin/gh', 0o755);
        $sandbox->write('run.json', '{"id":7,"run_attempt":1,"head_sha":"'.self::SHA.'","head_commit":{"tree_id":"'.self::SHA.'"}}');
        $step = $this->step('Build the check result');
        self::assertSame('check-raw-${{ github.event.workflow_run.head_sha }}-${{ github.event.workflow_run.run_attempt }}', $step['env']['RAW'] ?? null);

        new Process(['bash', '-e', '-c', $step['run'] ?? 'false'], __DIR__.'/../..', ['PATH' => $sandbox->root.'/bin:'.getenv('PATH'), 'UPLOADS' => $sandbox->root.'/uploads', 'RUNNER_TEMP' => $sandbox->root, 'RUN_ID' => '7', 'PARTS' => $parts, 'RAW' => 'check-raw-'.self::SHA.'-1'])->mustRun();

        $result = (array) json_decode((string) file_get_contents($sandbox->root.'/result/check-result.json'), true);
        self::assertSame([1, ...$expected], [$result['run_attempt'], $result['failed_gates'], $result['unparsed']]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, array{list<string>, bool}}>
     */
    public static function uploadsOfARun(): iterable
    {
        yield 'the reports of two attempts' => ['check', ['check-raw-SHA-2' => 'phpstan', 'check-raw-SHA-1' => 'tests'], [['tests'], false]];
        yield 'only the newer report' => ['check', ['check-raw-SHA-2' => 'phpstan'], [[], true]];
        yield 'every part failed' => ['check static gate-tests', ['check-raw-SHA-1' => 'tests', 'check-raw-SHA-1-static' => 'cs', 'check-raw-SHA-1-gate-tests' => 'tests'], [['tests', 'cs'], false]];
        yield 'the static part alone' => ['static', ['check-raw-SHA-1-static' => 'cs'], [['cs'], false]];
        yield 'a download that failed after its file was written' => ['check', ['check-raw-SHA-1' => 'dashes'], [[], true]];
        yield 'one of two reports is missing' => ['check static', ['check-raw-SHA-1-static' => 'cs'], [['cs'], true]];
    }

    #[DataProvider('jobsOfAnAttempt')]
    public function testItReadsTheReportsOfTheAttemptsFailedPartsOnly(string $jobs, string $parts): void
    {
        self::assertSame(1, preg_match("/--jq '([^']+)'/", $this->file('check-result'), $filter));

        self::assertSame($parts, trim(new Process(['jq', '-r', $filter[1] ?? ''], null, null, $jobs)->mustRun()->getOutput()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jobsOfAnAttempt(): iterable
    {
        yield 'a failed check job' => ['{"jobs":[{"name":"check","conclusion":"failure"}]}', 'check'];
        yield 'two failed parts beside a passed one' => ['{"jobs":[{"name":"check","conclusion":"success"},{"name":"static","conclusion":"failure"},{"name":"gate-tests","conclusion":"failure"}]}', 'static gate-tests'];
        yield 'passed parts beside a failed job' => ['{"jobs":[{"name":"check","conclusion":"success"},{"name":"x","conclusion":"failure"}]}', ''];
        yield 'no check job' => ['{"jobs":[]}', ''];
    }

    /**
     * @return array{run?: string, env?: array<string, string>}
     */
    private function step(string $name): array
    {
        /** @var array{jobs: array{publish: array{steps: list<array{name?: string, run?: string, env?: array<string, string>}>}}} $workflow */
        $workflow = Yaml::parse($this->file('check-result'));

        return array_find($workflow['jobs']['publish']['steps'], static fn (array $step): bool => $name === ($step['name'] ?? null)) ?? [];
    }

    private function file(string $workflow): string
    {
        return (string) file_get_contents(__DIR__.'/../../.github/workflows/'.$workflow.'.yml');
    }
}
