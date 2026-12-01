<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\CountCheckRuns;

use DateTimeImmutable;
use Intakt\Core\Build\UseCase\CountCheckRuns\CheckRuns;
use Intakt\Core\Build\UseCase\CountCheckRuns\CheckRunsOfTask;
use Intakt\Core\Build\UseCase\CountCheckRuns\CountCheckRunsCommand;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

#[CoversClass(CountCheckRunsCommand::class)]
#[UsesClass(CheckRunsOfTask::class)]
#[UsesClass(CheckRuns::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class CountCheckRunsCommandTest extends TestCase
{
    public function testTheCommandPrintsTheCountAndTheTotalSecondsOfATask(): void
    {
        $tester = $this->checkRunsCommand(
            $this->row('{"project":"sample","task":"42","run":"run-1","step":"hand_back_check"}', 0),
            $this->row('{"project":"sample","task":"42","run":"run-1","step":"pre_push_check","check_seconds":125}', 300),
        );

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("check runs 1\ncheck seconds 125\n", $tester->getDisplay());
    }

    public function testATaskWithoutCheckRowsPrintsZeroRunsAndZeroSeconds(): void
    {
        $tester = $this->checkRunsCommand();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame("check runs 0\ncheck seconds 0\n", $tester->getDisplay());
    }

    private function row(string $payload, int $second): RecordedEvent
    {
        return new RecordedEvent(Uuid::v4(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), new DateTimeImmutable('2026-11-20T10:00:00Z')->modify(sprintf('+%d seconds', $second)));
    }

    private function checkRunsCommand(RecordedEvent ...$rows): CommandTester
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('readOfKindsMentioning')->willReturn(new RecordedEvents(array_values($rows)));
        $application = new Application();
        $application->addCommand(new CountCheckRunsCommand(new CheckRunsOfTask($ledger)));
        $tester = new CommandTester($application->find('intakt:build:check-runs'));
        $tester->execute(['project' => 'sample', 'task' => '42']);

        return $tester;
    }
}
