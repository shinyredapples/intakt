<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge\UseCase\ReleaseLandingSlot;

use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\UseCase\ReleaseLandingSlot\ReleaseLandingSlotCommand;
use Intakt\Core\Merge\UseCase\ReleaseLandingSlot\ReleaseLandingSlotInput;
use Intakt\Plugin\Forge\Contract\ChangeId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[CoversClass(ReleaseLandingSlotCommand::class)]
#[CoversClass(ReleaseLandingSlotInput::class)]
#[UsesClass(LandingRelease::class)]
final class ReleaseLandingSlotCommandTest extends TestCase
{
    private BufferedOutput $output;

    public function testAReleaseWithAKnownReasonReleasesTheChange(): void
    {
        $landing = $this->createMock(LandingQueue::class);
        $landing->expects($this->once())->method('release')->with('alpha', new ChangeId('7'), LandingRelease::MergedHeadCiFailed)->willReturn(true);

        self::assertSame(Command::SUCCESS, $this->release($landing, self::input('alpha', '7', 'merged_head_ci_failed')));
        self::assertStringContainsString('Released pull request 7 of project alpha from landing (merged_head_ci_failed).', (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    public function testAReleaseOfAChangeWithNothingWaitingSaysSo(): void
    {
        $landing = self::createStub(LandingQueue::class);
        $landing->method('release')->willReturn(false);

        self::assertSame(Command::SUCCESS, $this->release($landing, self::input('alpha', '7', 'job_died')));
        self::assertStringContainsString('Pull request 7 of project alpha has no head waiting or landing.', $this->output->fetch());
    }

    /**
     * @return iterable<string, array{ReleaseLandingSlotInput, string}>
     */
    public static function refusedReleases(): iterable
    {
        yield 'an unknown reason' => [self::input('alpha', '7', 'finished'), '"finished" is no reason to release; use one of merged, merged_head_ci_failed, no_longer_ready, wait_ceiling, job_died.'];
        yield 'a reason in another case' => [self::input('alpha', '7', 'Merged'), '"Merged" is no reason to release'];
        yield 'an unknown project' => [self::input('unknown', '7', 'merged'), 'No project named "unknown" is configured.'];
        yield 'an empty change' => [self::input('alpha', '', 'merged'), 'A change id is not empty.'];
    }

    #[DataProvider('refusedReleases')]
    public function testARefusedReleaseReleasesNothing(ReleaseLandingSlotInput $input, string $why): void
    {
        $landing = $this->createMock(LandingQueue::class);
        $landing->expects($this->never())->method('release');

        self::assertSame(Command::FAILURE, $this->release($landing, $input));
        self::assertStringContainsString($why, (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    private static function input(string $project, string $change, string $reason): ReleaseLandingSlotInput
    {
        $input = new ReleaseLandingSlotInput();
        $input->project = $project;
        $input->change = $change;
        $input->reason = $reason;

        return $input;
    }

    private function release(LandingQueue $landing, ReleaseLandingSlotInput $input): int
    {
        $this->output = new BufferedOutput();

        return new ReleaseLandingSlotCommand($landing, ['alpha' => ['repository' => 'repos/alpha']])(new SymfonyStyle(new ArrayInput([]), $this->output), $input);
    }
}
