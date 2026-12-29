<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys;

use Intakt\Tests\Journeys\Support\ApprovingAnswer;
use Intakt\Tests\Journeys\Support\DemoCommandJourney;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

// The provider's answers are held until the waiting line was read from the running process, so the line is proven to appear during the wait and not in one piece with the verdict.
#[CoversNothing]
#[Group('journeys')]
final class DemoWaitingJourneyTest extends DemoCommandJourney
{
    private const float DEMO_SECONDS = 110.0;
    private const string WAITING = 'Waiting for correctness, security: 0 of 2 Code reviewers finished.';

    private ?ScriptDirectory $scripts = null;

    public function testARunningDemoNamesTheReviewersItWaitsOnBeforeItsVerdict(): void
    {
        $this->step('create the database', $this->createTheDatabase(...));
        $this->step('seed the sample project', $this->seedTheSampleProject(...));
        $scripts = $this->step('arm a provider that approves', $this->armTheApprovingProvider(...));
        $this->step('start the review server and one consumer', $this->startTheWorkers(...));
        $demo = $this->step('read the waiting line while the answers are held', fn (): Process => $this->readTheWaitingLine($scripts));
        $lines = $this->step('release the answers and read the verdict', fn (): array => $this->readTheVerdict($demo, $scripts));

        self::assertSame(self::WAITING, $lines[0]);
        self::assertGreaterThan(0, array_find_key($lines, static fn (string $line): bool => str_contains($line, '(round 1')), implode("\n", $lines));
        self::assertNotNull(array_find($lines, static fn (string $line): bool => str_starts_with($line, 'Open the review: ')));
    }

    protected function tearDown(): void
    {
        $this->scripts?->release();

        parent::tearDown();
    }

    protected function journey(): string
    {
        return 'a demo that says who it waits on';
    }

    private function armTheApprovingProvider(): ScriptDirectory
    {
        $this->scripts = $this->scripts();
        $this->scripts->arm(0.0, [ApprovingAnswer::streamed()]);

        return $this->scripts;
    }

    // Held only now, because the review server's board makes a scripted call too, and a held one would keep the server from starting.
    private function readTheWaitingLine(ScriptDirectory $scripts): Process
    {
        $scripts->hold();
        $demo = $this->demo(self::DEMO_SECONDS);
        $demo->start();
        $demo->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

        self::assertSame(self::WAITING."\n", $demo->getOutput(), $demo->getErrorOutput());
        self::assertTrue($demo->isRunning());

        return $demo;
    }

    /**
     * @return non-empty-list<string>
     */
    private function readTheVerdict(Process $demo, ScriptDirectory $scripts): array
    {
        $scripts->release();
        $demo->wait();

        return explode("\n", $demo->getOutput());
    }
}
