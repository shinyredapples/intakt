<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

// Runs the steps from the workflow file itself, so the tests break when the steps change.
#[CoversNothing]
final class InstallCheckWorkflowTest extends SandboxTestCase
{
    // A fake runner, because the real one installs the project; it records what the step hands it so the tests can see it.
    private const string FAKE_INSTALL_CHECK = <<<'SH'
        #!/bin/sh
        echo "$@" > install-check-arguments
        echo "${GITHUB_REPOSITORY-unset}" > install-check-repository
        SH;

    // A fake docker, because the runner has no CI image here; the alarm's arguments are what the test checks.
    private const string FAKE_DOCKER = <<<'SH'
        #!/bin/sh
        printf '%s\n' "$@" > docker-arguments
        SH;

    public function testItRunsOnlyOnItsScheduleOrByHand(): void
    {
        self::assertSame(['schedule', 'workflow_dispatch'], array_keys($this->workflow()['on'] ?? []));
    }

    public function testOnlyOneRunAtATimeAndNoneIsCancelled(): void
    {
        self::assertSame(['group' => 'install-check', 'cancel-in-progress' => false], $this->workflow()['concurrency'] ?? null);
    }

    public function testOnlyTheAlarmJobMayWriteIssues(): void
    {
        $workflow = $this->workflow();

        self::assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);
        self::assertArrayNotHasKey('permissions', $workflow['jobs']['install-check']);
        self::assertSame(['contents' => 'read', 'issues' => 'write'], $workflow['jobs']['alarm']['permissions'] ?? null);
    }

    public function testTheAlarmReportsAfterAFailedCheckToo(): void
    {
        $workflow = $this->workflow();

        self::assertSame('install-check', $workflow['jobs']['alarm']['needs'] ?? null);
        self::assertSame('always()', $workflow['jobs']['alarm']['if'] ?? null);
        $uploads = array_filter($workflow['jobs']['install-check']['steps'], static fn (array $step): bool => isset($step['uses']) && is_string($step['uses']) && str_starts_with($step['uses'], 'actions/upload-artifact@'));
        self::assertCount(1, $uploads);
        $upload = array_first($uploads);
        self::assertSame(['upload', 'always()'], [$upload['id'] ?? null, $upload['if'] ?? null]);
        self::assertSame(['name' => 'install-check', 'path' => 'var/install-check/', 'overwrite' => true], $upload['with'] ?? null);
    }

    public function testTheAlarmReadsOnlyTheArtifactOfItsOwnAttempt(): void
    {
        $jobs = $this->workflow()['jobs'];
        $own = '${{ needs.install-check.outputs.artifact-id }}';

        self::assertSame('${{ steps.upload.outputs.artifact-id }}', $jobs['install-check']['outputs']['artifact-id'] ?? null);
        self::assertSame("Require this attempt's report", array_first($jobs['alarm']['steps'])['name'] ?? null);
        self::assertSame(['ARTIFACT_ID' => $own], array_first($jobs['alarm']['steps'])['env'] ?? null);
        $downloads = array_filter($jobs['alarm']['steps'], static fn (array $step): bool => isset($step['uses']) && is_string($step['uses']) && str_starts_with($step['uses'], 'actions/download-artifact@'));
        self::assertCount(1, $downloads);
        self::assertSame(['artifact-ids' => $own, 'path' => '${{ runner.temp }}/install-check'], array_first($downloads)['with'] ?? null);
    }

    public function testAnAttemptThatUploadedNothingFailsTheAlarm(): void
    {
        $guard = $this->script('alarm', "Require this attempt's report");

        self::assertTrue($this->emptySandbox()->runScript($guard, ['ARTIFACT_ID' => '42'])->succeeded());
        $refused = $this->emptySandbox()->runScript($guard, ['ARTIFACT_ID' => '']);
        self::assertFalse($refused->succeeded());
        self::assertStringContainsString('::error::This attempt uploaded no install-check report', $refused->output);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function notExactlyOneReport(): iterable
    {
        yield 'none' => [[]];
        yield 'two' => [['first', 'second']];
    }

    /** @param list<string> $folders */
    #[DataProvider('notExactlyOneReport')]
    public function testTheAlarmRefusesAnArtifactWithoutExactlyOneReport(array $folders): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tmp/install-check/log.txt', '');
        foreach ($folders as $folder) {
            $sandbox->write("tmp/install-check/{$folder}/report.json", '{}');
        }

        $result = $sandbox->runScript($this->script('alarm', 'Report'), ['RUNNER_TEMP' => $sandbox->root.'/tmp', 'GITHUB_WORKSPACE' => $sandbox->root, 'CI_IMAGE' => 'intakt-ci:abc', 'RUN_LINK' => 'https://github.example/runs/1']);

        self::assertFalse($result->succeeded());
        self::assertStringContainsString('::error::The artifact does not hold exactly one report.json', $result->output);
    }

    public function testTheKeysAreOnlyOfferedInTheProjectsOwnRepository(): void
    {
        $withKeys = $this->step('install-check', 'Run the install check with the keys');
        $withoutKeys = $this->step('install-check', 'Run the install check without keys');

        self::assertSame("github.repository == 'shinyredapples/intakt'", $withKeys['if'] ?? null);
        self::assertSame("github.repository != 'shinyredapples/intakt'", $withoutKeys['if'] ?? null);
        self::assertArrayNotHasKey('env', $withoutKeys);
    }

    /** @return iterable<string, array{string}> */
    public static function checkSteps(): iterable
    {
        yield 'with the keys' => ['Run the install check with the keys'];
        yield 'without keys' => ['Run the install check without keys'];
    }

    #[DataProvider('checkSteps')]
    public function testTheCheckClonesTheRunningRepositoryAndFilesNoIssueItself(string $name): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/install-check', self::FAKE_INSTALL_CHECK);

        $result = $sandbox->runScript(
            'chmod +x bin/install-check; '.$this->script('install-check', $name),
            ['GITHUB_SERVER_URL' => 'https://github.example', 'GITHUB_REPOSITORY' => 'someone/fork'],
        );

        self::assertTrue($result->succeeded(), $result->errors.$result->output);
        self::assertSame("https://github.example/someone/fork.git\n", file_get_contents($sandbox->root.'/install-check-arguments'));
        self::assertSame("unset\n", file_get_contents($sandbox->root.'/install-check-repository'));
    }

    public function testTheAlarmGetsTheReportFromTheArtifact(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/docker', self::FAKE_DOCKER);
        $sandbox->write('bin/gh', "#!/bin/sh\n");
        $sandbox->write('tmp/install-check/2026-11-28T03-41-00/report.json', '{}');

        $result = $sandbox->runScript(
            'chmod +x bin/docker bin/gh; PATH="$PWD/bin:$PATH"; '.$this->script('alarm', 'Report'),
            ['RUNNER_TEMP' => $sandbox->root.'/tmp', 'GITHUB_WORKSPACE' => $sandbox->root, 'CI_IMAGE' => 'intakt-ci:abc', 'RUN_LINK' => 'https://github.example/runs/1'],
        );

        self::assertTrue($result->succeeded(), $result->errors.$result->output);
        $arguments = explode("\n", trim((string) file_get_contents($sandbox->root.'/docker-arguments')));
        self::assertSame(
            ['intakt-ci:abc', 'sh', '/workspace/.github/ci/run-on-copy.sh', 'bin/journey-alarm', '--run=https://github.example/runs/1', '--install-check=/install-check/2026-11-28T03-41-00/report.json'],
            array_slice($arguments, -6),
        );
        self::assertContains($sandbox->root.'/tmp/install-check:/install-check:ro', $arguments);
    }

    /** @return array{on?: array<string, mixed>, concurrency?: mixed, permissions?: mixed, jobs: array<string, array{permissions?: mixed, outputs?: array<string, string>, needs?: mixed, if?: mixed, steps: list<array<string, mixed>>}>} */
    private function workflow(): array
    {
        /** @var array{on?: array<string, mixed>, concurrency?: mixed, permissions?: mixed, jobs: array<string, array{permissions?: mixed, outputs?: array<string, string>, needs?: mixed, if?: mixed, steps: list<array<string, mixed>>}>} $workflow */
        $workflow = Yaml::parseFile(__DIR__.'/../../.github/workflows/install-check.yml');

        return $workflow;
    }

    /** @return array<string, mixed> */
    private function step(string $job, string $name): array
    {
        $steps = array_values(array_filter($this->workflow()['jobs'][$job]['steps'], static fn (array $step): bool => $name === ($step['name'] ?? null)));
        self::assertCount(1, $steps);

        return $steps[0];
    }

    private function script(string $job, string $name): string
    {
        $run = $this->step($job, $name)['run'] ?? null;
        self::assertIsString($run);

        return $run;
    }
}
