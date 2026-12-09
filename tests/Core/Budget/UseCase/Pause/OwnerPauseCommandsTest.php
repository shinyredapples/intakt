<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Pause;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\OutageWatch;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Domain\OwnerHoldEndRefused;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Pause\PauseCommand;
use Intakt\Core\Budget\UseCase\Resume\ResumeCommand;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Watchdog\HaltsInMemory;
use Intakt\Tests\Support\FlippableOutageStatus;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('persistence')]
#[CoversClass(PauseCommand::class)]
#[CoversClass(ResumeCommand::class)]
#[UsesClass(OwnerHoldEnd::class)]
#[UsesClass(OwnerHoldEndRefused::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(OwnerHoldRecord::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SharedHoldRecord::class)]
#[UsesClass(BudgetGuard::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(OutageWatch::class)]
#[UsesClass(StartDecision::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class OwnerPauseCommandsTest extends KernelTestCase
{
    private MockClock $clock;

    private EntityManagerInterface $entities;

    private BudgetGuard $guard;

    public function testThePauseCommandStopsModelStartsUntilTheResumeCommandLiftsIt(): void
    {
        self::assertSame(StartDecision::Start, $this->decide());

        $pause = $this->console('intakt:pause', ['until' => '+2 hours']);
        self::assertSame([Command::SUCCESS, StartDecision::Paused], [$pause->getStatusCode(), $this->decide()]);
        self::assertStringContainsString('Paused until', $pause->getDisplay());

        $resume = $this->console('intakt:resume', []);
        self::assertSame([Command::SUCCESS, StartDecision::Start], [$resume->getStatusCode(), $this->decide()]);
        self::assertStringContainsString('the owner\'s pause is lifted', $resume->getDisplay());
    }

    public function testAnApprovedMergeGoesThroughTheGuardWhileThePauseHolds(): void
    {
        $this->console('intakt:pause', ['until' => '+2 hours'])->assertCommandIsSuccessful();

        $this->entities->clear();
        self::assertSame([StartDecision::Paused, StartDecision::Start], [$this->guard->decide($this->account(), 0), $this->guard->decideMerge()]);
    }

    public function testThePauseCommandRefusesNewReviewRoundsUntilTheResumeCommandLiftsIt(): void
    {
        $this->console('intakt:pause', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        $this->entities->clear();
        self::assertSame(StartDecision::Paused, $this->guard->decideRound());

        $this->console('intakt:resume', [])->assertCommandIsSuccessful();
        $this->entities->clear();
        self::assertSame(StartDecision::Start, $this->guard->decideRound());
    }

    public function testThePauseCommandTakesTheLastEndTheDatabaseCanStore(): void
    {
        $pause = $this->console('intakt:pause', ['until' => '9999-12-31T23:59:59Z']);

        $pause->assertCommandIsSuccessful();
        self::assertSame(StartDecision::Paused, $this->decide());
    }

    public function testThePauseCommandTakesAUtcTimeAsItsEnd(): void
    {
        $pause = $this->console('intakt:pause', ['until' => '2999-01-02T08:00Z']);

        $pause->assertCommandIsSuccessful();
        self::assertStringContainsString('Paused until 2999-01-02 08:00:00 UTC', $pause->getDisplay());
        self::assertSame(StartDecision::Paused, $this->decide());
    }

    #[TestWith(['next blursday'], 'unreadable')]
    #[TestWith(['-1 minute'], 'behind now')]
    #[TestWith(['+0 seconds'], 'at now')]
    #[TestWith(['2999-01-02T08:00+02:00'], 'another offset')]
    #[TestWith(['2999-01-02 08:00 Europe/Berlin'], 'another zone')]
    #[TestWith(['+10000-01-01T00:00:00Z'], 'past the year 9999')]
    public function testThePauseCommandRefusesAnEndThatIsNotAUtcTimeAhead(string $until): void
    {
        $pause = $this->console('intakt:pause', ['until' => $until]);

        self::assertSame([Command::FAILURE, StartDecision::Start], [$pause->getStatusCode(), $this->decide()]);
    }

    public function testTheResumeCommandSucceedsWhenNoPauseIsInEffect(): void
    {
        $resume = $this->console('intakt:resume', []);

        $resume->assertCommandIsSuccessful();
        self::assertStringContainsString('No owner pause was in effect', $resume->getDisplay());
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = $entities;
        $this->clock = new MockClock();
        $readings = new ReadingsInMemory($this->clock);
        $readings->record(new WindowReading($this->account(), UsageWindow::FiveHour, new Usage(10.0, $this->clock->now()->modify('+4 hours'))));
        $readings->record(new WindowReading($this->account(), UsageWindow::Weekly, new Usage(5.0, $this->clock->now()->modify('+6 days'))));
        $this->guard = new BudgetGuard(
            new DoctrineHolds($entities, $this->clock),
            new CeilingStartGuard($readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]),
            new OutageWatch($readings, $this->clock, new EventDispatcher()),
            new HaltsInMemory(),
            new FlippableOutageStatus(),
        );
    }

    private function decide(): StartDecision
    {
        $this->entities->clear();

        return $this->guard->decide($this->account(), 0);
    }

    /**
     * @param array<string, string> $input
     */
    private function console(string $command, array $input): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find($command));
        $tester->execute($input);

        return $tester;
    }

    private function account(): Account
    {
        return new Account(Provider::ClaudeCode, 'main');
    }
}
