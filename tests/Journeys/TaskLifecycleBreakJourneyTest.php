<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Tests\Journeys\Support\JourneyTestCase;
use Intakt\Tests\Journeys\Support\TaskInstall;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

#[CoversNothing]
#[Group('journeys')]
final class TaskLifecycleBreakJourneyTest extends JourneyTestCase
{
    private const string JOURNEY = 'a task picked, built, reviewed and merged';
    // The first step that opens a page, because the steps before it use only the console.
    private const string BROKEN_STEP = 'the build passes';
    private const string LATER_STEP = 'the pull request is opened';
    private const string MISSING_PREFIX = '/forced-break';
    // Under the gate's 240 seconds for a journey, so a child that hangs fails here with its own reason.
    private const int CHILD_SECONDS = 200;

    public function testABrokenDashboardAddressFailsTheTaskJourneyAtTheStepThatReadsTheBuild(): void
    {
        $output = $this->step('run the task journey with a dashboard address that does not exist', $this->runTheBrokenJourney(...));

        $this->step('read that only the step that reads the build is named', fn () => $this->assertOnlyTheBrokenStepIsNamed($output));
    }

    protected function journey(): string
    {
        return 'forced break in the task journey';
    }

    private function runTheBrokenJourney(): string
    {
        $root = __DIR__.'/../..';
        $process = new Process(
            [PHP_BINARY, $root.'/vendor/bin/phpunit', '--no-configuration', '--group=journeys', '--bootstrap='.$root.'/vendor/autoload.php', __DIR__.'/TaskLifecycleJourneyTest.php'],
            $root,
            ['INTAKT_INSTANCE_URL' => $this->address().self::MISSING_PREFIX],
            null,
            self::CHILD_SECONDS,
        );
        $process->run();

        self::assertFalse($process->isSuccessful(), 'the journey passed although its dashboard address was broken');

        return $process->getOutput().$process->getErrorOutput();
    }

    private function assertOnlyTheBrokenStepIsNamed(string $output): void
    {
        self::assertStringContainsString('journey "'.self::JOURNEY.'" failed at step "'.self::BROKEN_STEP.'": GET /tasks/'.TaskInstall::PROJECT.'/'.TaskInstall::ISSUE.' did not answer 200', $output);
        self::assertSame(1, substr_count($output, ' failed at step "'), 'more than one step failed');
        self::assertStringContainsString('Tests: 1,', $output, 'more than the one journey ran');
        self::assertStringNotContainsString(self::LATER_STEP, $output);
    }
}
