<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\LimitOwnerWaits;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\OwnerPlaces;
use Intakt\Core\Review\UseCase\LimitOwnerWaits\PushesBeforeTheOwner;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Uid\Uuid;

// Two held pushes of two projects beside the case's own, because the cap of three then says whether that one counts.
#[Group('persistence')]
#[CoversClass(PushesBeforeTheOwner::class)]
#[CoversClass(OwnerPlaces::class)]
final class HeldPushPlacesOnSqliteTest extends KernelTestCase
{
    private RoundFixture $fixture;

    private HeldPushWaits $waits;

    /**
     * @return iterable<string, array{Closure(self): void, bool}>
     */
    public static function pushes(): iterable
    {
        yield 'asked about' => [static fn (self $test) => $test->waits->begin(self::push('alpha', 7, 'c')), true];
        yield 'answered or replaced' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->waits->end(self::push('alpha', 7, 'c'));
        }, false];
        yield 'of a project nobody watches' => [static fn (self $test) => $test->waits->begin(self::push('gamma', 7, 'c')), false];
        yield 'of a task parked on a question' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->park('alpha', 7);
        }, false];
        yield 'while a task of the same number is parked in another project' => [static function (self $test): void {
            $test->waits->begin(self::push('alpha', 7, 'c'));
            $test->park('beta', 7);
        }, true];
    }

    /**
     * @param Closure(self): void $given
     */
    #[DataProvider('pushes')]
    public function testAHeldPushTakesAPlaceOfTheInstallOnlyWhileItWaits(Closure $given, bool $counts): void
    {
        $this->waits->begin(self::push('alpha', 1, 'a'));
        $this->waits->begin(self::push('beta', 1, 'b'));
        $given($this);

        self::assertSame($counts, !$this->fixture->ownerPlaces()->take(self::ready()));
    }

    public function testTheQueuedMergeRequestTakesThePlaceAHeldPushGivesBack(): void
    {
        foreach (['a', 'b', 'c'] as $issue => $commit) {
            $this->waits->begin(self::push('alpha', $issue + 1, $commit));
        }

        $queued = $this->fixture->ownerPlaces()->take(self::ready());
        $this->waits->end(self::push('alpha', 3, 'c'));

        self::assertSame([false, true], [$queued, $this->fixture->ownerPlaces()->take(self::ready())]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]));
        $this->waits = new HeldPushWaits($this->fixture->ledger());
    }

    private static function push(string $project, int $issue, string $commit): HeldPush
    {
        return new HeldPush($project, $issue, str_repeat($commit, 40));
    }

    private function park(string $project, int $task): void
    {
        $record = new ParkedTaskRecord($project, $task, BuildQuestion::fromHandedBack('{"question":"Keep?","choices":["a","b"],"recommendation":"a"}'), new DateTimeImmutable('2026-12-20T10:00:00+00:00'), Uuid::v7()->toRfc4122());
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->insert(ParkedTaskRecord::TABLE, $record->row(), ParkedTaskRecord::rowTypes());
    }

    private static function ready(): ListedHead
    {
        return new ListedHead('alpha', 'https://github.com/acme/widgets/pull/4', str_repeat('4', 40));
    }
}
