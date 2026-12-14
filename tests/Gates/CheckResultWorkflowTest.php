<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversNothing]
final class CheckResultWorkflowTest extends TestCase
{
    public function testOnlyAFailedPullRequestRunStartsAJobThatOnlyReadsActionsAndMain(): void
    {
        $workflow = $this->file('check-result');

        self::assertStringContainsString("    workflows: [ci]\n    types: [completed]\npermissions: {}\njobs:\n  publish:\n    if: github.event.workflow_run.event == 'pull_request' && github.event.workflow_run.conclusion == 'failure'\n", $workflow);
        self::assertStringContainsString("    permissions:\n      actions: read\n    steps:\n      - uses: actions/checkout@", $workflow);
        self::assertStringContainsString("          ref: \${{ github.event.repository.default_branch }}\n          persist-credentials: false\n", $workflow);
        self::assertSame([2, 1, 0], [substr_count($workflow, 'permissions:'), substr_count($workflow, 'actions/checkout@'), substr_count($workflow, 'secrets.')]);
    }

    public function testBothSidesNameTheRawReportByHeadAndAttempt(): void
    {
        self::assertStringContainsString("report\n        if: failure() && github.event_name == 'pull_request'\n", $this->file('ci'));
        self::assertStringContainsString("          name: check-raw-\${{ github.event.pull_request.head.sha }}-\${{ github.run_attempt }}\n", $this->file('ci'));
        self::assertStringContainsString('--volume "$check_result:/check-result" --env INTAKT_CHECK_RESULT=/check-result/raw.json', $this->file('ci'));
        self::assertStringContainsString("          name: check-raw-\${{ github.event.workflow_run.head_sha }}-\${{ github.event.workflow_run.run_attempt }}\n", $this->file('check-result'));
    }

    public function testAMissingReportStillGivesAResultOfThatAttempt(): void
    {
        $workflow = $this->file('check-result');

        self::assertStringContainsString('api="repos/$GITHUB_REPOSITORY/actions/runs/$RUN_ID/attempts/$ATTEMPT"', $workflow);
        self::assertStringContainsString("        continue-on-error: true\n        uses: actions/download-artifact@", $workflow);
        self::assertStringContainsString("        if: steps.check.outputs.failed == 'true'\n        run: bin/check-result ", $workflow);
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
        yield 'a passed check job beside a failed job' => ['{"jobs":[{"name":"check","conclusion":"success"},{"name":"journeys","conclusion":"failure"}]}', 'false'];
        yield 'a cancelled check job' => ['{"jobs":[{"name":"check","conclusion":"cancelled"}]}', 'false'];
        yield 'no check job' => ['{"jobs":[]}', 'false'];
    }

    private function file(string $workflow): string
    {
        return (string) file_get_contents(__DIR__.'/../../.github/workflows/'.$workflow.'.yml');
    }
}
