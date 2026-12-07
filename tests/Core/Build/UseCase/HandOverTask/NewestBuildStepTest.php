<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\HandOverTask;

use Intakt\Core\Build\UseCase\HandOverTask\NewestBuildStep;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NewestBuildStep::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
final class NewestBuildStepTest extends TestCase
{
    private ReadBackLedger $ledger;

    public function testTheNewestBuildStepOfTheTaskIsItsLastRecordedRow(): void
    {
        $this->stepOf('acme', '7');
        $newest = $this->stepOf('acme', '7');

        self::assertSame($newest, new NewestBuildStep($this->ledger)->of('acme', 7));
    }

    public function testAStepOfAnotherProjectOrTaskIsNotTheTasks(): void
    {
        $own = $this->stepOf('acme', '7');
        $this->stepOf('other', '7');
        $this->stepOf('acme', '77');

        self::assertSame($own, new NewestBuildStep($this->ledger)->of('acme', 7));
    }

    public function testATaskWithoutABuildStepHasNone(): void
    {
        $this->stepOf('other', '7');

        self::assertNull(new NewestBuildStep($this->ledger)->of('acme', 7));
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
    }

    private function stepOf(string $project, string $task): string
    {
        $payload = json_encode(['project' => $project, 'task' => $task, 'run' => 'run-1', 'step' => 'build_job', 'outcome' => 'passed'], JSON_THROW_ON_ERROR);
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload))->succeeded());

        return (string) array_last([...$this->ledger->readOfKind(LedgerEventKind::BuildStepEnded)])?->id->toRfc4122();
    }
}
