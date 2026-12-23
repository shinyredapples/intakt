<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\PendingHead;
use Intakt\Core\Watcher\Domain\SeenChange;
use Intakt\Core\Watcher\Infrastructure\HeadCiObservations;
use Intakt\Core\Watcher\Infrastructure\StoredOwedReads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;

#[Group('persistence')]
#[CoversClass(StoredOwedReads::class)]
#[UsesClass(ListedHead::class)]
final class StoredOwedReadsTest extends KernelTestCase
{
    private const string FIX = 'https://github.com/acme/widget/pull/4871';

    private EntityManagerInterface $entities;

    private MockClock $clock;

    /**
     * @param list<HeadAdmission> $reads
     */
    #[DataProvider('heads')]
    public function testAReadIsOwedWhileTheHeadIsKeptAndItsLastReadWasNotGreen(?string $kept, array $reads, bool $owed): void
    {
        $this->entities->persist(new SeenChange('alpha', self::FIX, $this->open('a')));
        if (null !== $kept) {
            $this->entities->persist(new PendingHead('alpha', $this->open($kept), $this->clock->now()));
        }

        $this->entities->flush();
        foreach ($reads as $read) {
            new HeadCiObservations($this->entities, $this->clock)->observe('alpha', new HeadDecision($this->open('a'), $read, null));
        }

        // Long after the read was due, because an outage or a refused read moves nothing and the watcher still owes it.
        $this->clock->modify('+1 day');

        self::assertSame($owed, new StoredOwedReads($this->entities)->isOwedOn(new ListedHead('alpha', self::FIX, str_repeat('a', 40))));
    }

    /**
     * @return iterable<string, array{?string, list<HeadAdmission>, bool}>
     */
    public static function heads(): iterable
    {
        yield 'a kept head never read' => ['a', [], true];
        yield 'a kept head read pending' => ['a', [HeadAdmission::Pending], true];
        yield 'a kept head read green' => ['a', [HeadAdmission::Green], false];
        yield 'a kept head read pending again after green' => ['a', [HeadAdmission::Green, HeadAdmission::Pending], true];
        yield 'a head no longer kept' => [null, [], false];
        yield 'another head kept for the pull request' => ['b', [], false];
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->entities = self::getContainer()->get(EntityManagerInterface::class);
        $this->clock = new MockClock(new DateTimeImmutable('2026-12-11T10:00:00Z'));
    }

    private function open(string $head): OpenChange
    {
        return new OpenChange(new ChangeId(self::FIX), new CommitId(str_repeat($head, 40)), $this->clock->now());
    }
}
