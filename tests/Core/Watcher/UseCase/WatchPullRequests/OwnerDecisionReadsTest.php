<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\OwnerDecisionReads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

#[CoversClass(OwnerDecisionReads::class)]
#[UsesClass(ListedHead::class)]
#[UsesClass(OpenChange::class)]
final class OwnerDecisionReadsTest extends TestCase
{
    private const string UPDATED = '2026-11-25T09:00:00+00:00';

    private MockClock $clock;

    private OwnerDecisionReads $reads;

    public function testAHeadReadAtItsPresentUpdateTimeIsDueAgainAfterTenMinutes(): void
    {
        $this->clock->sleep(OwnerDecisionReads::QUIET_SECONDS);
        $this->reads->settled('alpha', $this->open());
        $settled = $this->reads->isDue('alpha', $this->open());
        $this->clock->sleep(OwnerDecisionReads::SETTLED_SECONDS - 1);
        $stillSettled = $this->reads->isDue('alpha', $this->open());
        $this->clock->sleep(1);

        self::assertSame([false, false, true], [$settled, $stillSettled, $this->reads->isDue('alpha', $this->open())]);
    }

    public function testAHeadIsQuietOnlyTwoMinutesAfterItsUpdateBecauseASecondDecisionCanShareItsTime(): void
    {
        $this->clock->sleep(OwnerDecisionReads::QUIET_SECONDS - 1);
        $before = $this->reads->isQuiet($this->open());
        $this->clock->sleep(1);

        self::assertSame([false, true], [$before, $this->reads->isQuiet($this->open())]);
    }

    public function testANewUpdateTimeANewHeadAndAnotherProjectAreEachDue(): void
    {
        $this->clock->sleep(OwnerDecisionReads::QUIET_SECONDS);
        $this->reads->settled('alpha', $this->open());

        self::assertSame([true, true, true], [
            $this->reads->isDue('alpha', $this->open(updated: '2026-11-25T09:00:01+00:00')),
            $this->reads->isDue('alpha', $this->open(head: 'b')),
            $this->reads->isDue('beta', $this->open()),
        ]);
    }

    // Because the listed head shows only after its own read which earlier heads share its decision, and an answer on one that joins them was not read yet.
    public function testAReadOfTheEarlierHeadsIsDueAgainOnceAnotherOneJoinsThem(): void
    {
        $earlier = array_map(static fn (string $head): ListedHead => new ListedHead('alpha', 'https://github.com/acme/widget/pull/7', str_repeat($head, 40)), ['b', 'c']);
        $due = fn (): array => array_map(fn (?array $heads): bool => $this->reads->isDue('alpha', $this->open(), $heads), ['the listed head' => null, 'none' => [], 'one' => [$earlier[0]], 'two' => $earlier]);

        $this->reads->settled('alpha', $this->open(), []);
        $withNone = $due();
        $this->reads->settled('alpha', $this->open(), [$earlier[0]]);

        self::assertSame([
            ['the listed head' => true, 'none' => false, 'one' => true, 'two' => true],
            ['the listed head' => true, 'none' => false, 'one' => false, 'two' => true],
        ], [$withNone, $due()]);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(self::UPDATED);
        $this->reads = new OwnerDecisionReads(new ArrayAdapter(), $this->clock);
    }

    private function open(string $head = 'a', string $updated = self::UPDATED): OpenChange
    {
        $updatedAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $updated, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $updatedAt);

        return new OpenChange(new ChangeId('https://github.com/acme/widget/pull/7'), new CommitId(str_repeat($head, 40)), $updatedAt);
    }
}
