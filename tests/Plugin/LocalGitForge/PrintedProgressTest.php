<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Review\Contract\ReviewerNames;
use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\PrintedProgress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;

#[CoversClass(PrintedProgress::class)]
#[CoversClass(ReviewerNames::class)]
#[UsesClass(RoundProgress::class)]
final class PrintedProgressTest extends TestCase
{
    public function testTheFirstReportNamesEveryReviewerTheDemoWaitsOn(): void
    {
        self::assertSame(
            ['Waiting for correctness, security: 0 of 2 Code reviewers finished.'],
            $this->linesAfter($this->waitingOn(2, 'correctness', 'security')),
        );
    }

    public function testAPollThatChangesNothingPrintsNoSecondLine(): void
    {
        $progress = $this->waitingOn(2, 'correctness', 'security');

        self::assertCount(1, $this->linesAfter($progress, $progress, $progress));
    }

    public function testAStartedReviewerPrintsNoSecondLineBecauseTheDemoStillWaitsOnIt(): void
    {
        $queued = $this->waitingOn(1, 'correctness');
        $running = new RoundProgress(0, 1, false, [], 1, waitingOn: new ReviewerNames('correctness'));

        self::assertCount(1, $this->linesAfter($queued, $running));
    }

    public function testAFinishedReviewerIsNoLongerNamed(): void
    {
        self::assertSame(
            [
                'Waiting for correctness, security: 0 of 2 Code reviewers finished.',
                'Waiting for security: 1 of 2 Code reviewers finished.',
            ],
            $this->linesAfter($this->waitingOn(2, 'correctness', 'security'), $this->waitingOn(2, 'security')),
        );
    }

    public function testWhenEveryReviewerFinishedTheLineNamesTheVerdictStep(): void
    {
        self::assertSame(['Every Code reviewer finished: the verdict step is next.'], $this->linesAfter($this->waitingOn(2)));
    }

    public function testAJudgedRoundPrintsNoWaitingLineBecauseItsReportFollows(): void
    {
        self::assertSame([], $this->linesAfter(new RoundProgress(2, 2, true)));
    }

    public function testARoleNameThatLooksLikeAConsoleTagIsPrintedAsItIsWritten(): void
    {
        self::assertSame(
            ['Waiting for <info>security</info>: 0 of 1 Code reviewers finished.'],
            $this->linesAfter($this->waitingOn(1, '<info>security</info>')),
        );
    }

    private function waitingOn(int $reviewers, string ...$names): RoundProgress
    {
        return new RoundProgress($reviewers - count($names), $reviewers, false, waitingOn: new ReviewerNames(...$names));
    }

    /**
     * @return list<string>
     */
    private function linesAfter(RoundProgress ...$reported): array
    {
        $output = new BufferedOutput();
        $progress = new PrintedProgress($output);

        foreach ($reported as $one) {
            $progress->reached($one);
        }

        return array_values(array_filter(explode("\n", $output->fetch()), static fn (string $line): bool => '' !== $line));
    }
}
