<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\DemoReviewCommand;
use Intakt\Tests\Journeys\Support\DemoCommandJourney;
use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;

// Run as its own console process beside a real consumer, because only then does the exit code and the wall time a visitor sees get measured.
#[CoversNothing]
#[Group('journeys')]
final class DemoRateLimitedJourneyTest extends DemoCommandJourney
{
    private const string RETRY_AFTER_SECONDS = '300';
    // A fifth of the provider's five minutes, because a cold container of the console and the consumer needs room on a busy machine.
    private const float DEMO_SECONDS = 60.0;

    public function testADemoWhoseProviderAnswers429EndsWithTheBusyMessageAndExit1WellBeforeTheProvidersWait(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm a provider that answers every call with a 429', $this->armTheRateLimitedProvider(...));
        $this->step('start the review server and one consumer', $this->startTheWorkers(...));
        $demo = $this->step('run the demo', $this->runTheDemo(...));

        self::assertSame(Command::FAILURE, $demo['exit'], $demo['output']);
        self::assertStringStartsWith('Waiting for correctness, security: 0 of 2 Code reviewers finished.', $demo['output']);
        self::assertStringContainsString(DemoReviewCommand::PROVIDER_BUSY, preg_replace('/\s+/', ' ', $demo['output']) ?? '');
        self::assertStringNotContainsString('Open the review', $demo['output']);
        self::assertLessThan(self::DEMO_SECONDS, $demo['seconds']);
        self::assertNotSame([], $scripts->calls(), 'the provider was never called, so no 429 reached the reviewer');
    }

    protected function journey(): string
    {
        return 'a demo whose provider is rate-limited';
    }

    private function armTheRateLimitedProvider(): ScriptDirectory
    {
        $scripts = $this->scripts();
        $body = json_encode(['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'Number of requests has exceeded your rate limit.']], JSON_THROW_ON_ERROR);
        $scripts->arm(0.0, [['content_type' => 'application/json', 'body' => $body, 'status' => 429, 'retry_after' => self::RETRY_AFTER_SECONDS]]);

        return $scripts;
    }

    /**
     * @return array{exit: ?int, output: string, seconds: float}
     */
    private function runTheDemo(): array
    {
        $demo = $this->demo(self::DEMO_SECONDS * 2);
        $started = MonotonicSeconds::now();
        $demo->run();

        return ['exit' => $demo->getExitCode(), 'output' => $demo->getOutput().$demo->getErrorOutput(), 'seconds' => MonotonicSeconds::now() - $started];
    }
}
