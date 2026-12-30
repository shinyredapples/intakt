<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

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
use Intakt\Core\Budget\Infrastructure\DeployMark;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Budget\UseCase\Drain\DrainedDeploy;
use Intakt\Core\Budget\UseCase\Drain\DrainInput;
use Intakt\Core\Budget\UseCase\Drain\DrainInputRefused;
use Intakt\Core\Budget\UseCase\Pause\PauseCommand;
use Intakt\Core\Budget\UseCase\Resume\ResumeCommand;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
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
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Filesystem\Filesystem;

#[Group('persistence')]
#[CoversClass(DrainCommand::class)]
#[CoversClass(DrainInput::class)]
#[CoversClass(DrainInputRefused::class)]
#[CoversClass(UndrainCommand::class)]
#[CoversClass(OwnerHoldEnd::class)]
#[CoversClass(OwnerHoldEndRefused::class)]
#[UsesClass(DrainedDeploy::class)]
#[UsesClass(DeployGroupCleanup::class)]
#[UsesClass(PauseCommand::class)]
#[UsesClass(ResumeCommand::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(DeployOwnership::class)]
#[UsesClass(DeployReviewAdmissionMark::class)]
#[UsesClass(DeployMark::class)]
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
final class OwnerDrainCommandsTest extends KernelTestCase
{
    private MockClock $clock;

    private EntityManagerInterface $entities;

    private BudgetGuard $guard;

    public function testTheDrainCommandStopsModelStartsUntilTheUndrainCommandLiftsIt(): void
    {
        self::assertSame(StartDecision::Start, $this->decide());

        $drain = $this->console('intakt:drain', ['until' => '+2 hours']);
        self::assertSame([Command::SUCCESS, StartDecision::Draining], [$drain->getStatusCode(), $this->decide()]);
        self::assertStringContainsString('Draining until', $drain->getDisplay());

        $undrain = $this->console('intakt:undrain', []);
        self::assertSame([Command::SUCCESS, StartDecision::Start], [$undrain->getStatusCode(), $this->decide()]);
        self::assertStringContainsString('the owner\'s drain is lifted', $undrain->getDisplay());
    }

    public function testTheMergeGuardRefusesAnApprovedMergeWhileTheDrainHolds(): void
    {
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        $this->entities->clear();
        self::assertSame(StartDecision::Draining, $this->guard->decideMerge());

        $this->console('intakt:undrain', [])->assertCommandIsSuccessful();
        $this->entities->clear();
        self::assertSame(StartDecision::Start, $this->guard->decideMerge());
    }

    public function testTheResumeCommandLeavesTheOwnerDrainInEffect(): void
    {
        $this->console('intakt:pause', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();

        $this->console('intakt:resume', [])->assertCommandIsSuccessful();

        $this->entities->clear();
        self::assertSame([StartDecision::Draining, StartDecision::Draining], [$this->guard->decide($this->account(), 0), $this->guard->decideMerge()]);
    }

    public function testTheUndrainCommandLeavesTheOwnerPauseInEffectAndLetsApprovedMergesThrough(): void
    {
        $this->console('intakt:pause', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();

        $this->console('intakt:undrain', [])->assertCommandIsSuccessful();

        $this->entities->clear();
        self::assertSame([StartDecision::Paused, StartDecision::Start], [$this->guard->decide($this->account(), 0), $this->guard->decideMerge()]);
    }

    public function testTheDrainLapsesAtTheEndTheOwnerChose(): void
    {
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();

        // A few seconds past it, because the command reads the install's own clock, which started after this test's.
        $this->clock->sleep(2 * 3600 + 5);

        self::assertSame(StartDecision::Start, $this->decide());
    }

    public function testTheDrainCommandTakesAUtcTimeAsItsEnd(): void
    {
        $drain = $this->console('intakt:drain', ['until' => '2999-01-02T08:00Z']);

        $drain->assertCommandIsSuccessful();
        self::assertStringContainsString('Draining until 2999-01-02 08:00:00 UTC', $drain->getDisplay());
        self::assertSame(StartDecision::Draining, $this->decide());
    }

    #[TestWith(['next blursday'], 'unreadable')]
    #[TestWith(['-1 minute'], 'behind now')]
    #[TestWith(['+0 seconds'], 'at now')]
    #[TestWith(['2999-01-02T08:00+02:00'], 'another offset')]
    #[TestWith(['2999-01-02 08:00 Europe/Berlin'], 'another zone')]
    #[TestWith(['+10000-01-01T00:00:00Z'], 'past the year 9999')]
    #[TestWith(['2999-02-29T08:00Z'], 'a day the calendar lacks')]
    #[TestWith(['2999-03-01T24:15Z'], 'an hour past 23')]
    public function testTheDrainCommandRefusesAnEndThatIsNotAUtcTimeAhead(string $until): void
    {
        $drain = $this->console('intakt:drain', ['until' => $until]);

        self::assertSame([Command::FAILURE, StartDecision::Start], [$drain->getStatusCode(), $this->decide()]);
        self::assertStringContainsString('UTC', $drain->getDisplay());
    }

    /**
     * @param list<string> $words
     */
    #[TestWith([['--wait', 'true'], 'after "--"'], 'a deploy without the separator')]
    #[TestWith([['--wait', '+2 hours'], 'after "--"'], 'an end word without the separator')]
    #[TestWith([['--wait'], 'after "--"'], 'a deploy without anything')]
    #[TestWith([['--wait', '--'], 'no command follows'], 'a separator without a command')]
    #[TestWith([['--wait', '--', ''], 'no command follows'], 'an empty command name')]
    #[TestWith([['--wait', '--', '', 'true'], 'no command follows'], 'an empty command name before other words')]
    #[TestWith([['+2 hours', '--wait', '--', 'true'], '--wait takes no end'], 'an end before the separator')]
    #[TestWith([['+2 hours', '--', 'true'], 'a drain takes only its end'], 'a command without --wait')]
    #[TestWith([['+2', 'hours'], 'a drain takes only its end'], 'an end without quotes')]
    #[TestWith([[], 'give the end of the drain'], 'nothing at all')]
    public function testTheDrainCommandRefusesWordsItCannotTellApartAndDrainsNothing(array $words, string $reason): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $output = new BufferedOutput();

        $exit = new Application($kernel)->find('intakt:drain')->run(new ArgvInput(['bin/console', 'intakt:drain', ...$words]), $output);

        self::assertSame([Command::FAILURE, StartDecision::Start], [$exit, $this->decide()]);
        self::assertStringContainsString($reason, preg_replace('/\s+/', ' ', $output->fetch()) ?? '');
    }

    // Through the whole console, because it reads options too, and with -v, because the suite silences it; only the process table is a stand-in, an empty one, so the machine's other processes cannot decide the end.
    public function testADeployRunsTheCommandAfterTheSeparatorWithItsWordsAsTypedAndLiftsItsDrain(): void
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $files = new Filesystem();
        $table = sys_get_temp_dir().'/intakt-empty-process-table-'.bin2hex(random_bytes(6));
        $files->mkdir($table);
        self::getContainer()->set('test.intakt.deploy_group_cleanup', new DeployGroupCleanup(processTable: $table));
        $mark = self::getContainer()->getParameter('kernel.share_dir').'/deploy/review-admission-closed';
        $console = new Application($kernel);
        $console->setAutoExit(false);
        $output = new BufferedOutput();

        try {
            $exit = $console->run(new ArgvInput(['bin/console', 'intakt:drain', '-v', '--wait', '--', 'sh', '-c', 'cat "$0"; printf "[%s]" "$@"', $mark, '--wait', '--help', '--', '', 'two words']), $output);
        } finally {
            $files->remove($table);
        }

        $printed = $output->fetch();
        self::assertSame(Command::SUCCESS, $exit, $printed);
        self::assertStringContainsString('"closed":true}[--wait][--help][--][][two words]', $printed);
        self::assertStringContainsString('the deploy\'s drain is lifted', $printed);
        self::assertSame(StartDecision::Start, $this->decide());
        self::assertFileDoesNotExist($mark);
    }

    public function testAnEmptyCommandNameLeavesTheOwnersDrainInPlace(): void
    {
        $this->console('intakt:drain', ['until' => '2999-01-02T08:00Z'])->assertCommandIsSuccessful();
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        $exit = new Application($kernel)->find('intakt:drain')->run(new ArgvInput(['bin/console', 'intakt:drain', '--wait', '--', '']), new BufferedOutput());

        self::assertSame([Command::FAILURE, StartDecision::Draining], [$exit, $this->decide()]);
    }

    public function testTheUndrainCommandSucceedsWhenNoDrainIsInEffect(): void
    {
        $undrain = $this->console('intakt:undrain', []);

        $undrain->assertCommandIsSuccessful();
        self::assertStringContainsString('No owner drain was in effect', $undrain->getDisplay());
    }

    public function testTheUndrainCommandRemovesTheDeploysReviewAdmissionMarkWithTheDrain(): void
    {
        $mark = self::getContainer()->getParameter('kernel.share_dir').'/deploy/review-admission-closed';
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        new Filesystem()->dumpFile($mark, '{"drain":null,"closed":true}');

        try {
            $this->console('intakt:undrain', [])->assertCommandIsSuccessful();

            self::assertFileDoesNotExist($mark);
        } finally {
            new Filesystem()->remove($mark);
        }
    }

    // A folder at the mark's path fails the read for every user, root too, so the failure does not depend on who runs the test.
    public function testTheUndrainCommandReportsAMarkItCannotReadAndKeepsTheDrainAndWhatStandsAtItsPath(): void
    {
        $mark = self::getContainer()->getParameter('kernel.share_dir').'/deploy/review-admission-closed';
        $files = new Filesystem();
        $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();
        $files->dumpFile($mark.'/inside', 'the owner\'s file');

        try {
            $undrain = $this->console('intakt:undrain', []);

            self::assertSame([Command::FAILURE, StartDecision::Draining], [$undrain->getStatusCode(), $this->decide()]);
            self::assertStringContainsString('(it is not a regular file), so no review round starts', preg_replace('/\s+/', ' ', $undrain->getDisplay()) ?? '');
            self::assertStringEqualsFile($mark.'/inside', 'the owner\'s file');
        } finally {
            $files->remove($mark);
        }
    }

    public function testTheDrainCommandReportsAMarkItCannotReadAndKeepsWhatStandsAtItsPath(): void
    {
        $mark = self::getContainer()->getParameter('kernel.share_dir').'/deploy/review-admission-closed';
        $files = new Filesystem();
        $files->dumpFile($mark.'/inside', 'the owner\'s file');

        try {
            $drain = $this->console('intakt:drain', ['until' => '+2 hours']);

            self::assertSame(Command::FAILURE, $drain->getStatusCode());
            self::assertStringContainsString('(it is not a regular file)', preg_replace('/\s+/', ' ', $drain->getDisplay()) ?? '');
            self::assertStringEqualsFile($mark.'/inside', 'the owner\'s file');
        } finally {
            $files->remove($mark);
        }
    }

    public function testTheDrainCommandMakesADeploysMarkNoLongerNameTheDeploysDrain(): void
    {
        $mark = self::getContainer()->getParameter('kernel.share_dir').'/deploy/review-admission-closed';
        new Filesystem()->dumpFile($mark, '{"drain":"the-deploys-token","closed":true}');

        try {
            $this->console('intakt:drain', ['until' => '+2 hours'])->assertCommandIsSuccessful();

            self::assertStringEqualsFile($mark, '{"drain":null,"closed":true}');
        } finally {
            new Filesystem()->remove($mark);
        }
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
