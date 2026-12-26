<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReturnHandedOverHead;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\ReturnHandedOverHead\HandedOverHeadsCommand;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

#[Group('persistence')]
#[CoversClass(HandedOverHeadsCommand::class)]
#[CoversClass(ReviewLaneHeads::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(PushedHead::class)]
#[UsesClass(ReviewCycleLimit::class)]
final class HandedOverHeadsCommandTest extends KernelTestCase
{
    private const string HANDED_OVER = 'https://github.com/acme/widgets/pull/7';
    private const string QUEUED = 'https://github.com/acme/widgets/pull/8';
    private const int CYCLE_LIMIT = 3;
    private const string BOOT_FAILURE = 'The server did not start.';

    private int $completedCycles = 0;
    private MockClock $clock;
    private BufferedOutput $output;

    public function testTheHandedOverHeadsAreListedWithoutTheQueuedOnes(): void
    {
        $exit = $this->command();

        $printed = $this->output->fetch();
        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString(self::HANDED_OVER, $printed);
        self::assertStringContainsString(str_repeat('1', 40), $printed);
        self::assertStringContainsString('2026-12-07T10:20:00+00:00', $printed);
        self::assertStringNotContainsString(self::QUEUED, $printed);
    }

    public function testAHeadHandedBackAfterAFailedBootIsListedWithItsFullHeadReasonAndFixBesideTheHandedOverOnes(): void
    {
        $this->handBackTheQueuedHead();

        $exit = $this->command();

        $printed = (string) preg_replace('/\s+/', ' ', $this->output->fetch());
        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString(self::HANDED_OVER, $printed);
        self::assertStringContainsString(sprintf('%s %s %s', self::QUEUED, str_repeat('2', 40), self::BOOT_FAILURE), $printed);
        self::assertStringContainsString('push a fix to the change', $printed);
        self::assertStringContainsString('intakt:review:retry <change>', $printed);
    }

    public function testAFailedBootsReasonIsListedWithTheFormattingTagsItNames(): void
    {
        $this->handBackTheQueuedHead('Unexpected element <info> in config.xml');

        $this->command();

        self::assertStringContainsString('Unexpected element <info> in config.xml', (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    public function testAnInstallWithOnlyAFailedBootsHandBackListsIt(): void
    {
        $this->heads()->returnHandedOver('alpha', new ChangeId(self::HANDED_OVER), $this->clock->now());
        $this->handBackTheQueuedHead();

        $exit = $this->command();

        $printed = $this->output->fetch();
        self::assertSame([Command::SUCCESS, false, true], [$exit, str_contains($printed, 'No head is handed over.'), str_contains($printed, self::QUEUED)]);
    }

    public function testAHeadHandedBackAfterAFailedBootIsNotPutBackAndStaysParked(): void
    {
        $this->handBackTheQueuedHead();

        $exit = $this->command('alpha', self::QUEUED);

        self::assertSame(Command::FAILURE, $exit);
        $refusal = (string) preg_replace('/\s+/', ' ', $this->output->fetch());
        self::assertStringContainsString('push a fix to the change instead', $refusal);
        self::assertStringContainsString('intakt:review:retry <change>', $refusal);
        self::assertSame([self::BOOT_FAILURE, '2027'], [$this->heads()->queued('alpha', new ChangeId(self::QUEUED))?->bootFailure, $this->heads()->queued('alpha', new ChangeId(self::QUEUED))?->lookAgainAt->format('Y')]);
    }

    public function testAnInstallWithoutHandedOverHeadsSaysSo(): void
    {
        $this->heads()->returnHandedOver('alpha', new ChangeId(self::HANDED_OVER), $this->clock->now());

        $exit = $this->command();

        self::assertSame([Command::SUCCESS, true], [$exit, str_contains($this->output->fetch(), 'No head is handed over.')]);
    }

    public function testAHeadPutBackIsDueAtOnceWithItsMissedStartTimesEmptied(): void
    {
        $this->clock->sleep(3600);

        $exit = $this->command('alpha', self::HANDED_OVER);

        $head = $this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER));
        self::assertSame(Command::SUCCESS, $exit);
        self::assertSame([null, null, null, null, '11:00:00'], [$head?->handedOverAt, $head?->noRunsSince, $head?->ciReadAt, $head?->ciNudgedAt, $head?->lookAgainAt->format('H:i:s')]);
        self::assertCount(2, $this->heads()->due($this->clock->now()));
    }

    #[TestWith(['alpha', self::QUEUED], 'a head still queued')]
    #[TestWith(['beta', self::HANDED_OVER], 'the same change in another project')]
    #[TestWith(['alpha', 'https://github.com/acme/widgets/pull/9'], 'a change without a head')]
    public function testAHeadThatIsNotHandedOverIsNotPutBack(string $project, string $change): void
    {
        $exit = $this->command($project, $change);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('is handed over.', $this->output->fetch());
        self::assertNotNull($this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER))?->handedOverAt);
    }

    #[TestWith([self::CYCLE_LIMIT], 'at the limit')]
    #[TestWith([self::CYCLE_LIMIT + 1], 'past the limit')]
    public function testAHeadWhoseChangeRanOutOfReviewCyclesIsNotPutBack(int $cycles): void
    {
        $this->completedCycles = $cycles;

        $exit = $this->command('alpha', self::HANDED_OVER);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString(sprintf('completed %d review cycles (limit 3)', $cycles), $this->output->fetch());
        self::assertNotNull($this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER))?->handedOverAt);
    }

    #[TestWith(['alpha', self::QUEUED], 'a head still queued')]
    #[TestWith(['alpha', 'https://github.com/acme/widgets/pull/9'], 'a change without a head')]
    public function testAChangeOutOfReviewCyclesWithoutAHandedOverHeadIsToldNoHeadIsHandedOver(string $project, string $change): void
    {
        $this->completedCycles = self::CYCLE_LIMIT;

        $exit = $this->command($project, $change);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString(sprintf('No head of change %s of project %s is handed over.', $change, $project), (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    public function testAHeadWhoseChangeHasOneReviewCycleLeftIsPutBack(): void
    {
        $this->completedCycles = self::CYCLE_LIMIT - 1;

        $exit = $this->command('alpha', self::HANDED_OVER);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertNull($this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER))?->handedOverAt);
    }

    #[TestWith(['alpha', null], 'no change')]
    #[TestWith(['alpha', '  '], 'a blank change')]
    public function testAProjectWithoutAChangePutsNothingBack(string $project, ?string $change): void
    {
        $exit = $this->command($project, $change);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('Name both the project and the change', $this->output->fetch());
    }

    protected function setUp(): void
    {
        EmptyDatabase::in(self::getContainer());
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-12-07 10:00:00 UTC');
        $this->output = new BufferedOutput();
        $heads = $this->heads();
        $heads->queue(new PushedHead('alpha', new ChangeId(self::HANDED_OVER), new CommitId(str_repeat('1', 40))), $this->clock->now());
        $heads->queue(new PushedHead('alpha', new ChangeId(self::QUEUED), new CommitId(str_repeat('2', 40))), $this->clock->now());
        $queued = $heads->queued('alpha', new ChangeId(self::HANDED_OVER));
        self::assertInstanceOf(ReviewLaneHead::class, $queued);
        $heads->recordNoRuns($queued, $this->clock->now());
        $look = $heads->startLook($queued);
        self::assertIsInt($look);
        self::assertTrue($heads->claimRead($queued, $look, $this->clock->now()->modify('+10 minutes')));
        self::assertTrue($heads->claimNudge($queued, $this->clock->now()->modify('+10 minutes'), $this->clock->now()->modify('+10 minutes')));
        self::assertTrue($heads->handOver($queued, $look, $this->clock->now()->modify('+20 minutes')));
    }

    private function command(?string $project = null, ?string $change = null): int
    {
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('completedCycles')->willReturn($this->completedCycles);
        $command = new HandedOverHeadsCommand($this->heads(), $requests, $this->clock, self::CYCLE_LIMIT);

        return $command(new SymfonyStyle(new ArrayInput([]), $this->output), $project, $change);
    }

    private function handBackTheQueuedHead(string $reason = self::BOOT_FAILURE): void
    {
        $this->heads()->handBackFailedBoot(new PushedHead('alpha', new ChangeId(self::QUEUED), new CommitId(str_repeat('2', 40))), $this->clock->now()->modify('+1 year'), $reason);
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}
