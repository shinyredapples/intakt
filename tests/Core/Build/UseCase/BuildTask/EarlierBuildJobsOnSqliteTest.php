<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Contract\BuildStepOutcome;
use Intakt\Core\Build\Domain\BuildLimits;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Build\Domain\TaskSoFar;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\EarlierBuildJobs;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\EventRecord;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// On the install's own database, because the times and the order of equal times come from the ledger's stored rows.
#[Group('persistence')]
#[CoversClass(EarlierBuildJobs::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(BuildLimits::class)]
#[UsesClass(BuildUsage::class)]
#[UsesClass(SessionUsage::class)]
#[UsesClass(TaskSoFar::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(EventRecord::class)]
final class EarlierBuildJobsOnSqliteTest extends KernelTestCase
{
    private MockClock $clock;

    private DoctrineLedger $ledger;

    public function testATaskSoFarCountsTheStoredTimesAndUsageOfEarlierJobsAndAFullSessionForAClonedRunWithoutAJob(): void
    {
        $this->append(new BuildRun('sample', 42, 'run-1'), EndedStep::of(BuildStep::Clone, null));
        $this->clock->sleep(700);
        $this->append(new BuildRun('sample', 42, 'run-1'), new EndedStep(BuildStep::BuildJob, BuildStepOutcome::Passed, null, null, SessionUsage::read(new BuildUsage(1000, 200, 0, 0))));
        $this->clock->sleep(60);
        $this->append(new BuildRun('sample', 42, 'run-2'), EndedStep::of(BuildStep::Clone, 'the clone failed'));
        $this->append(new BuildRun('sample', 42, 'run-3'), EndedStep::of(BuildStep::Clone, null));

        self::assertEquals(new TaskSoFar(700 + BuildLimits::SESSION_SECONDS, 1200), new EarlierBuildJobs($this->ledger)->of(new BuildRun('sample', 42, 'run-now')));
    }

    public function testAJobRowWithoutARunAndAPassedCloneRowStoredAfterItInTheSameSecondCountTwoSessions(): void
    {
        $this->appendUnnamed('{"project":"sample","task":"42","step":"build_job","outcome":"passed"}');
        $this->appendUnnamed('{"project":"sample","task":"42","step":"clone","outcome":"passed"}');

        self::assertEquals(new TaskSoFar(2 * BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($this->ledger)->of(new BuildRun('sample', 42, 'run-now')));
    }

    public function testAJobStampedBeforeItsCloneWithinTheSameSecondCountsAFullSession(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $payload = '{"project":"sample","task":"42","run":"prior","step":"%s","outcome":"passed"}';
        $late = new DoctrineLedger($registry, new MockClock('2026-11-20T10:00:00.900000Z'));
        $early = new DoctrineLedger($registry, new MockClock('2026-11-20T10:00:00.100000Z'));
        self::assertTrue($late->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, sprintf($payload, 'clone')))->succeeded());
        self::assertTrue($early->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, sprintf($payload, 'build_job')))->succeeded());

        self::assertEquals(new TaskSoFar(BuildLimits::SESSION_SECONDS, 0), new EarlierBuildJobs($early)->of(new BuildRun('sample', 42, 'run-now')));
    }

    protected function setUp(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        $manager = $registry->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $tool = new SchemaTool($manager);
        $tool->dropDatabase();
        $tool->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->clock = new MockClock('2026-11-20 10:00:00', 'UTC');
        $this->ledger = new DoctrineLedger($registry, $this->clock);
    }

    private function append(BuildRun $run, EndedStep $ended): void
    {
        $this->appendUnnamed($run->stepPayload($ended));
    }

    private function appendUnnamed(string $payload): void
    {
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload));
        self::assertTrue($appended->succeeded(), (string) $appended->failure);
    }
}
