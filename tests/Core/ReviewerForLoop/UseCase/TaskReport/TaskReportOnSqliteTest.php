<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\UseCase\TaskReport;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\ReviewerForLoop\Domain\TaskHandOver;
use Intakt\Core\ReviewerForLoop\Domain\TaskOutcomes;
use Intakt\Core\ReviewerForLoop\Domain\TaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskEvents;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerTaskReport;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Intakt\Core\ReviewerForLoop\Infrastructure\TaskEvent;
use Intakt\Core\ReviewerForLoop\UseCase\TaskReport\TaskReportCommand;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\ConsoleDisplay;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

// On the container and the install's own database, because the times come from the stored rows and a pull request finds its task through the build rows of an earlier week.
#[Group('persistence')]
#[CoversClass(TaskReportCommand::class)]
#[UsesClass(LedgerTaskReport::class)]
#[UsesClass(LedgerTaskEvents::class)]
#[UsesClass(TaskEvent::class)]
#[UsesClass(TaskReport::class)]
#[UsesClass(TaskOutcomes::class)]
#[UsesClass(TaskHandOver::class)]
#[UsesClass(Week::class)]
#[UsesClass(RecordedMoment::class)]
#[UsesClass(ConsoleDisplay::class)]
final class TaskReportOnSqliteTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const string CHANGE = 'https://github.com/acme/alpha/pull/7';

    public function testTheRecordedLedgerPrintsBuildsSendBacksAndHandOversByCausePerTask(): void
    {
        $this->at('2026-12-10T10:00:00Z');
        $this->step(['task' => '42', 'step' => 'clone']);
        $this->step(['task' => '42', 'step' => 'pull_request', 'change' => self::CHANGE]);
        $this->at('2026-12-15T10:00:00Z');
        $this->row(LedgerEventKind::ReworkAccepted, ['change' => self::CHANGE, 'run' => '1']);
        $this->step(['task' => '42', 'step' => 'clone']);
        $this->step(['task' => '42', 'step' => 'build_job', 'outcome' => 'failed', 'failure' => 'usage limit reached, resets at 18:00']);
        $this->row(LedgerEventKind::ReviewCyclesHandedOver, ['change' => self::CHANGE, 'cause' => 'review_cycles', 'cycles' => 5, 'limit' => 5]);
        $this->step(['task' => '51', 'step' => 'clone']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '51', 'cause' => 'review_budget']);
        $this->row(LedgerEventKind::TaskHandedOver, ['task' => '60', 'cause' => 'review_budget']);

        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(<<<'TEXT'
            Tasks of project alpha, week from 2026-12-14T00:00:00Z to 2026-12-21T00:00:00Z
             ------ -------- ------------ ---------------------
              task   builds   send-backs   hand-overs by cause
             ------ -------- ------------ ---------------------
              #42    1        1            review_cycles 1
              #51    1        0            review_budget 1
              #60    0        0            review_budget 1
             ------ -------- ------------ ---------------------

            tasks: 3; builds: 2; send-backs: 1; hand-overs: 3
            hand-overs by cause: review_budget 2, review_cycles 1

            TEXT, implode("\n", array_map(rtrim(...), explode("\n", $tester->getDisplay()))));
    }

    public function testWithoutAnEndTheWeekIsTheSevenDaysBeforeNow(): void
    {
        $this->at('2026-12-13T23:59:59Z');
        $this->step(['task' => '41', 'step' => 'clone']);
        $this->at('2026-12-14T00:00:00Z');
        $this->step(['task' => '42', 'step' => 'clone']);
        $this->at('2026-12-21T00:00:00Z');
        $this->step(['task' => '43', 'step' => 'clone']);

        $display = $this->report()->getDisplay();

        self::assertStringContainsString('week from 2026-12-14T00:00:00Z to 2026-12-21T00:00:00Z', $display);
        self::assertStringContainsString('tasks: 1; builds: 1; send-backs: 0; hand-overs: 0', $display);
        self::assertStringContainsString('hand-overs by cause: none', $display);
        self::assertStringContainsString('#42', $display);
    }

    public function testAWeekWithoutEventsSaysSoAndSucceeds(): void
    {
        $tester = $this->report(['--until' => '2026-12-21T00:00:00Z']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('No build, send-back or hand-over of a task is recorded in this week.', $tester->getDisplay());
    }

    public function testAnEndOfTheWeekThatIsNoMomentIsRefused(): void
    {
        $tester = $this->report(['--until' => '2026-02-30T00:00:00Z']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertThat($tester->getDisplay(), ConsoleDisplay::shows('Cannot read the end of the week 2026-02-30T00:00:00Z.'));
    }

    protected function setUp(): void
    {
        $this->at('2026-12-21T00:00:00Z');
        EmptyDatabase::rowsIn(self::getContainer());
    }

    private function at(string $moment): void
    {
        self::mockTime($moment);
    }

    /**
     * @param array<string, string> $fields
     */
    private function step(array $fields): void
    {
        $this->row(LedgerEventKind::BuildStepEnded, ['outcome' => 'passed', ...$fields]);
    }

    /**
     * @param array<string, int|string> $fields
     */
    private function row(LedgerEventKind $kind, array $fields): void
    {
        $ledger = self::getContainer()->get(Ledger::class);
        self::assertInstanceOf(Ledger::class, $ledger);
        $appended = $ledger->append(new LedgerEvent($kind, json_encode(['project' => 'alpha', ...$fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));
        self::assertTrue($appended->succeeded(), (string) $appended->failure);
    }

    /**
     * @param array<string, string> $options
     */
    private function report(array $options = []): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester(new Application(self::$kernel)->find('intakt:reviewer-for-loop:task-report'));
        $tester->execute(['project' => 'alpha', ...$options]);

        return $tester;
    }
}
