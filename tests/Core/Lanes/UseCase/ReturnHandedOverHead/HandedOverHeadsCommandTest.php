<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\ReturnHandedOverHead;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Lanes\Domain\PushedHead;
use Intakt\Core\Lanes\Domain\RedCiSendBack;
use Intakt\Core\Lanes\Domain\ReviewCycleLimit;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Lanes\Infrastructure\RedCiSendBacks;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\Infrastructure\UsedReviewCycles;
use Intakt\Core\Lanes\UseCase\ReturnHandedOverHead\HandedOverHeadsCommand;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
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
#[UsesClass(UsedReviewCycles::class)]
#[UsesClass(RedCiSendBacks::class)]
#[UsesClass(RedCiSendBack::class)]
final class HandedOverHeadsCommandTest extends KernelTestCase
{
    private const string HANDED_OVER = 'https://github.com/acme/widgets/pull/7';
    private const string QUEUED = 'https://github.com/acme/widgets/pull/8';
    private const int CYCLE_LIMIT = 3;

    private int $completedCycles = 0;
    private InMemoryLedger $ledger;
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
        self::assertStringContainsString(sprintf('used %d review cycles (limit 3)', $cycles), (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
        self::assertNotNull($this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER))?->handedOverAt);
    }

    public function testAHeadWhoseChangeACountedRedCiSendBackBroughtToTheLimitIsNotPutBack(): void
    {
        $this->completedCycles = self::CYCLE_LIMIT - 1;
        $this->sentBackRedInARow(RedCiSendBack::FREE_IN_A_ROW + 1);

        $exit = $this->command('alpha', self::HANDED_OVER);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('used 3 review cycles (limit 3)', (string) preg_replace('/\s+/', ' ', $this->output->fetch()));
    }

    public function testFreeRedCiSendBacksLeaveTheChangeItsLastCycleToPutBack(): void
    {
        $this->completedCycles = self::CYCLE_LIMIT - 1;
        $this->sentBackRedInARow(RedCiSendBack::FREE_IN_A_ROW);

        self::assertSame(Command::SUCCESS, $this->command('alpha', self::HANDED_OVER));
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
        $this->ledger = new InMemoryLedger();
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
        $command = new HandedOverHeadsCommand($this->heads(), new UsedReviewCycles($requests, new RedCiSendBacks($this->ledger)), $this->clock, self::CYCLE_LIMIT);

        return $command(new SymfonyStyle(new ArrayInput([]), $this->output), $project, $change);
    }

    private function sentBackRedInARow(int $sendBacks): void
    {
        $head = $this->heads()->queued('alpha', new ChangeId(self::HANDED_OVER));
        self::assertInstanceOf(ReviewLaneHead::class, $head);
        for ($earlier = 0; $earlier < $sendBacks; ++$earlier) {
            self::assertTrue(new RedCiSendBacks($this->ledger)->record(RedCiSendBack::after($head, $this->completedCycles, $earlier)));
        }
    }

    private function heads(): ReviewLaneHeads
    {
        return new ReviewLaneHeads(self::getContainer()->get(EntityManagerInterface::class));
    }
}
