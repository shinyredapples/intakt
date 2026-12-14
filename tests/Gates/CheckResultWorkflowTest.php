<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * @phpstan-type Step array{name?: string, uses?: string, if?: string, run?: string, with?: array<string, mixed>, 'continue-on-error'?: bool}
 * @phpstan-type WorkflowFile array{on: array<string, mixed>, permissions: array<string, string>, jobs: array<string, array{permissions?: array<string, string>, if?: string, steps: list<Step>}>}
 */
#[CoversNothing]
final class CheckResultWorkflowTest extends TestCase
{
    public function testOnlyAFailedPullRequestRunOfCiStartsTheJobAndItMayOnlyReadActions(): void
    {
        $workflow = $this->workflow('check-result');

        self::assertSame(['workflow_run' => ['workflows' => ['ci'], 'types' => ['completed']]], $workflow['on']);
        self::assertSame([], $workflow['permissions']);
        self::assertSame(['actions' => 'read'], $workflow['jobs']['publish']['permissions'] ?? null);
        self::assertSame("github.event.workflow_run.event == 'pull_request' && github.event.workflow_run.conclusion == 'failure'", $workflow['jobs']['publish']['if'] ?? null);
    }

    public function testTheJobChecksOutOnlyTheDefaultBranchWithoutCredentialsAndReadsNoSecret(): void
    {
        self::assertSame(['ref' => '${{ github.event.repository.default_branch }}', 'persist-credentials' => false], $this->workflow('check-result')['jobs']['publish']['steps'][0]['with'] ?? null);
        self::assertStringNotContainsString('secrets.', (string) file_get_contents(__DIR__.'/../../.github/workflows/check-result.yml'));
    }

    public function testBothWorkflowsNameTheRawReportByTheHeadAndTheAttempt(): void
    {
        $upload = $this->step('ci', 'check', 'Upload the raw check report');

        self::assertSame("failure() && github.event_name == 'pull_request'", $upload['if'] ?? null);
        self::assertSame('check-raw-${{ github.event.pull_request.head.sha }}-${{ github.run_attempt }}', $upload['with']['name'] ?? null);
        self::assertSame('check-raw-${{ github.event.workflow_run.head_sha }}-${{ github.event.workflow_run.run_attempt }}', $this->step('check-result', 'publish', 'Download the raw check report')['with']['name'] ?? null);
    }

    public function testTheGatesStepMountsAWritableFolderForTheRawReport(): void
    {
        $run = $this->step('ci', 'check', 'Run the gates')['run'] ?? '';

        self::assertStringContainsString('chmod a+rwx "$check_result"', $run);
        self::assertStringContainsString('--volume "$check_result:/check-result" --env INTAKT_CHECK_RESULT=/check-result/raw.json', $run);
    }

    public function testAMissingReportStillGivesAResultOfThatAttempt(): void
    {
        self::assertTrue($this->step('check-result', 'publish', 'Download the raw check report')['continue-on-error'] ?? false);
        self::assertSame("steps.check.outputs.failed == 'true'", $this->step('check-result', 'publish', 'Build the check result')['if'] ?? null);
        self::assertStringContainsString('runs/$RUN_ID/attempts/$ATTEMPT"', $this->step('check-result', 'publish', 'Look up the failed check job of this attempt')['run'] ?? '');
    }

    #[DataProvider('jobsOfAnAttempt')]
    public function testTheJobPublishesOnlyWhenTheCheckJobOfTheAttemptFailed(string $jobs, string $failed): void
    {
        self::assertSame(1, preg_match("/--jq '([^']+)'/", $this->step('check-result', 'publish', 'Look up the failed check job of this attempt')['run'] ?? '', $filter));
        $jq = new Process(['jq', '-r', $filter[1] ?? ''], null, null, $jobs);

        self::assertSame($failed, trim($jq->mustRun()->getOutput()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function jobsOfAnAttempt(): iterable
    {
        yield 'a failed check job' => ['{"jobs":[{"name":"changes","conclusion":"success"},{"name":"check","conclusion":"failure"}]}', 'true'];
        yield 'a passed check job beside a failed job' => ['{"jobs":[{"name":"check","conclusion":"success"},{"name":"journeys","conclusion":"failure"}]}', 'false'];
        yield 'a cancelled check job' => ['{"jobs":[{"name":"check","conclusion":"cancelled"}]}', 'false'];
        yield 'no check job' => ['{"jobs":[]}', 'false'];
    }

    /**
     * @return Step
     */
    private function step(string $workflow, string $job, string $name): array
    {
        $steps = array_filter($this->workflow($workflow)['jobs'][$job]['steps'] ?? [], static fn (array $step): bool => $name === ($step['name'] ?? null));
        self::assertCount(1, $steps, $name);

        return array_first($steps) ?? [];
    }

    /**
     * @return WorkflowFile
     */
    private function workflow(string $name): array
    {
        /** @var WorkflowFile $workflow */
        $workflow = Yaml::parseFile(__DIR__.'/../../.github/workflows/'.$name.'.yml');

        return $workflow;
    }
}
