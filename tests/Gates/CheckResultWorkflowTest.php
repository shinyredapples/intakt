<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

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

    public function testCiUploadsTheRawReportByHeadAndAttempt(): void
    {
        self::assertStringContainsString("report\n        if: failure() && github.event_name == 'pull_request'\n", $this->file('ci'));
        self::assertStringContainsString('name: check-raw-${{ github.event.pull_request.head.sha }}-${{ github.run_attempt }}', $this->file('ci'));
        self::assertStringContainsString('--volume "$check_result:/check-result" --env INTAKT_CHECK_RESULT=/check-result/raw.json', $this->file('ci'));
        self::assertStringContainsString("continue-on-error: true\n        uses: actions/download-artifact@", $this->file('check-result'));
    }

    /**
     * @param array<int, string> $uploads
     * @param list<string>       $gates
     */
    #[DataProvider('uploadsOfTwoAttempts')]
    public function testTheFirstAttemptGetsOnlyItsOwnReport(array $uploads, array $gates, bool $unparsed): void
    {
        $sandbox = $this->emptySandbox();
        preg_match('/name: (check-raw-.+)\n/', $this->file('check-result'), $name);
        preg_match('/run: (bin\/check-result .+)\n/', $this->file('check-result'), $command);
        foreach ($uploads as $attempt => $gate) {
            if (strtr($name[1] ?? '', ['${{ github.event.workflow_run.head_sha }}' => self::SHA, '${{ github.event.workflow_run.run_attempt }}' => 1]) === 'check-raw-'.self::SHA.'-'.$attempt) {
                $sandbox->write('raw/raw.json', '{"failed":["'.$gate.'"],"tests":[]}');
            }
        }
        $sandbox->write('run.json', '{"id":7,"run_attempt":1,"head_sha":"'.self::SHA.'","head_commit":{"tree_id":"'.self::SHA.'"}}');

        new Process(['sh', '-c', $command[1] ?? 'false'], __DIR__.'/../..', ['RUNNER_TEMP' => $sandbox->root])->mustRun();

        $result = (array) json_decode((string) file_get_contents($sandbox->root.'/result/check-result.json'), true);
        self::assertSame([1, $gates, $unparsed], [$result['run_attempt'], $result['failed_gates'], $result['unparsed']]);
    }

    /**
     * @return iterable<string, array{array<int, string>, list<string>, bool}>
     */
    public static function uploadsOfTwoAttempts(): iterable
    {
        yield 'both reports' => [[2 => 'phpstan', 1 => 'cs'], ['cs'], false];
        yield 'only the newer report' => [[2 => 'phpstan'], [], true];
    }

    #[DataProvider('jobsOfAnAttempt')]
    public function testItPublishesOnlyWhenTheAttemptsCheckJobFailed(string $jobs, string $failed): void
    {
        self::assertSame(1, preg_match("/--jq '([^']+)'/", $this->file('check-result'), $filter));

        self::assertSame($failed, trim(new Process(['jq', '-r', $filter[1] ?? ''], null, null, $jobs)->mustRun()->getOutput()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jobsOfAnAttempt(): iterable
    {
        yield 'a failed check job' => ['{"jobs":[{"name":"check","conclusion":"failure"}]}', 'true'];
        yield 'a passed check job beside a failed job' => ['{"jobs":[{"name":"check","conclusion":"success"},{"name":"x","conclusion":"failure"}]}', 'false'];
        yield 'no check job' => ['{"jobs":[]}', 'false'];
    }

    private function file(string $workflow): string
    {
        return (string) file_get_contents(__DIR__.'/../../.github/workflows/'.$workflow.'.yml');
    }
}
