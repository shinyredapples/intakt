<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Watcher\Contract\ChangeMentions;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

// On the real ledger, because the texts are matched by the database's LIKE, where a backslash or a quote must match itself.
#[Group('persistence')]
#[CoversClass(ChangeMentions::class)]
#[UsesClass(DoctrineLedger::class)]
final class ChangeMentionsTest extends KernelTestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private DoctrineLedger $ledger;

    public function testEverySpellingOfThePullRequestsAddressIsRead(): void
    {
        $spellings = [self::PULL, self::PULL.'/', self::PULL.'#discussion', self::PULL.'?tab=files', self::PULL.' ', self::PULL."\n", 'https://github.com/Acme/Widgets/pull/7'];

        foreach ($spellings as $spelling) {
            $this->record('alpha', $spelling, 0);
            $this->record('alpha', $spelling, JSON_UNESCAPED_SLASHES);
        }

        self::assertCount(2 * count($spellings), $this->readFor('alpha', self::PULL));
    }

    // Because a number the address does not end at would read every longer number beginning with it, so a listing of pull requests 1 to 9 read the whole history.
    public function testTheLinesOfALongerNumberBeginningWithTheSameDigitsAreNotRead(): void
    {
        foreach (['70', '79', '700', '7000'] as $number) {
            $this->record('alpha', 'https://github.com/acme/widgets/pull/'.$number, 0);
            $this->record('alpha', 'https://github.com/acme/widgets/pull/'.$number.'/', JSON_UNESCAPED_SLASHES);
        }
        $this->record('alpha', self::PULL, 0);

        self::assertSame([self::PULL], array_column($this->readFor('alpha', self::PULL), 'change'));
    }

    public function testAChangeThatIsNoPullRequestReadsItsProjectsLinesInEitherEscaping(): void
    {
        $this->record('acme/widgets', 'widgets#7', 0);
        $this->record('acme/widgets', 'widgets#8', JSON_UNESCAPED_SLASHES);
        $this->record('acme/other', 'widgets#7', 0);

        self::assertSame(['widgets#7', 'widgets#8'], array_column($this->readFor('acme/widgets', 'Widgets#7'), 'change'));
    }

    protected function setUp(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->ledger = new DoctrineLedger($registry, new MockClock('2026-12-19T10:00:00+00:00'));
    }

    private function record(string $project, string $change, int $flags): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => $project, 'change' => $change], JSON_THROW_ON_ERROR | $flags)))->succeeded());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readFor(string $project, string $change): array
    {
        $lines = [];

        foreach ($this->ledger->readOfKindsMentioning(ChangeMentions::of($project, $change), LedgerEventKind::ChangeHandedToIntakt) as $recorded) {
            $line = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($line);
            $lines[] = $line;
        }

        return $lines;
    }
}
