<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\ProjectNames;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Dashboard\Domain\ProjectOrder;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Dashboard\Infrastructure\ConfiguredProjects;
use Intakt\Core\Dashboard\Infrastructure\CurrentBuildTasks;
use Intakt\Core\Dashboard\Infrastructure\FilterProjects;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviewPages;
use Intakt\Core\Dashboard\Infrastructure\LedgerReviews;
use Intakt\Core\Dashboard\Infrastructure\LedgerRounds;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Tests\Support\ListedReviews;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(FilterProjects::class)]
#[CoversClass(ProjectOrder::class)]
#[CoversClass(ConfiguredProjects::class)]
#[CoversClass(LedgerReviews::class)]
#[CoversClass(LedgerReviewPages::class)]
#[CoversClass(LedgerRounds::class)]
#[UsesClass(CurrentBuildTasks::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(ProjectNames::class)]
final class FilterProjectsTest extends TestCase
{
    public function testAReviewedAndABuiltProjectThatDifferOnlyInCaseComeInByteOrderWhicheverWasListedFirst(): void
    {
        self::assertSame(['Zeta', 'zeta'], $this->projectsOf(['zeta'], ['Zeta'])->names());
        self::assertSame(['Zeta', 'zeta'], $this->projectsOf(['Zeta'], ['zeta'])->names());
    }

    public function testAConfiguredProjectIsListedBeforeItsFirstReview(): void
    {
        self::assertSame(['alpha', 'idle', 'watched', 'zeta'], $this->projectsOf(['zeta'], ['alpha'], ['idle'])->names());
    }

    public function testAPageProjectThatDiffersFromASharedOneOnlyInCaseComesInByteOrder(): void
    {
        self::assertSame(['Zeta', 'zeta'], $this->projectsOf(['zeta'])->namesWith(['Zeta']));
    }

    public function testAPageProjectWithALeadingZeroComesBeforeTheSameNumberWithout(): void
    {
        self::assertSame(['alpha', 'zeta-02', 'zeta-2'], $this->projectsOf(['zeta-2', 'alpha'])->namesWith(['zeta-02']));
    }

    public function testAProjectWithSeveralRoundsIsListedOnceBesideBuiltConfiguredAndPageProjects(): void
    {
        self::assertSame(['alpha', 'built', 'idle', 'page', 'watched', 'zeta'], $this->projectsOf(['zeta', 'alpha', 'zeta', 'alpha'], ['built'], ['idle'])->namesWith(['page']));
    }

    public function testANumericProjectNameStaysAStringInNaturalOrder(): void
    {
        self::assertSame(['9', '10', 'web'], $this->projectsOf(['10', 'web', '9', '10'])->names());
    }

    public function testAnUnreadableStartNamesNoProject(): void
    {
        $projects = $this->filterOn([$this->unreadableStart(), $this->start('r1', 'zeta')]);

        self::assertSame(['zeta'], $projects->names());
    }

    public function testOnlyTheEarliestReadableRoundOfAProjectIsItsFirstRound(): void
    {
        $projects = $this->filterOn([
            $this->unreadableStart(),
            $this->start('r1', 'zeta'),
            $this->start('r2', 'alpha'),
            $this->start('r3', 'zeta'),
            $this->start('r1', 'zeta'),
        ]);

        self::assertTrue($projects->isFirstRoundOf('r1', 'zeta'));
        self::assertTrue($projects->isFirstRoundOf('r2', 'alpha'));
        self::assertFalse($projects->isFirstRoundOf('r3', 'zeta'));
        self::assertFalse($projects->isFirstRoundOf('r1', 'alpha'));
        self::assertFalse($projects->isFirstRoundOf('r9', 'unknown'));
    }

    public function testARepeatedStartOfARoundKeepsTheProjectOfItsFirstReadableStart(): void
    {
        $projects = $this->filterOn([$this->start('r1', 'zeta'), $this->start('r1', 'alpha')]);

        self::assertSame(['zeta'], $projects->names());
        self::assertFalse($projects->isFirstRoundOf('r1', 'alpha'));
    }

    public function testTheFilterReadsOnlyTheReviewStartsAndNeverTheWholeLedger(): void
    {
        $kinds = [];
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects($this->never())->method('readInOrder');
        $ledger->expects($this->never())->method('readMentioning');
        $ledger->expects($this->never())->method('readOfKinds');
        $ledger->method('readOfKind')->willReturnCallback(function (LedgerEventKind $kind) use (&$kinds): RecordedEvents {
            $kinds[] = $kind;

            return new RecordedEvents(LedgerEventKind::ReviewStarted === $kind ? [$this->start('r1', 'zeta'), $this->start('r2', 'alpha')] : []);
        });
        $projects = new FilterProjects(ListedReviews::on($ledger), $this->configured([]));

        $names = $projects->names();
        $first = $projects->isFirstRoundOf('r1', 'zeta');

        self::assertSame(['alpha', 'zeta'], $names);
        self::assertTrue($first);
        // The build steps are read too, because the test's kept build state is always behind and catches up from them.
        self::assertSame([LedgerEventKind::ReviewStarted, LedgerEventKind::ReviewStarted], array_values(array_filter($kinds, static fn (LedgerEventKind $kind): bool => LedgerEventKind::BuildStepEnded !== $kind)));
    }

    /**
     * @param list<string> $reviewed
     * @param list<string> $built
     * @param list<string> $configured
     */
    private function projectsOf(array $reviewed, array $built = [], array $configured = []): FilterProjects
    {
        return $this->filterOn(array_map(fn (string $project, int $index): RecordedEvent => $this->start('r'.($index + 1), $project), $reviewed, array_keys($reviewed)), $built, $configured);
    }

    private function unreadableStart(): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::ReviewStarted, '{"project": "broken"'), new DateTimeImmutable('2026-11-10T12:00:00+00:00'));
    }

    private function start(string $round, string $project): RecordedEvent
    {
        $payload = json_encode(['round' => $round, 'project' => $project, 'reviewers' => 1], JSON_THROW_ON_ERROR);

        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::ReviewStarted, $payload), new DateTimeImmutable('2026-11-10T12:00:00+00:00'));
    }

    /**
     * @param list<RecordedEvent> $starts
     * @param list<string>        $built
     * @param list<string>        $configured
     */
    private function filterOn(array $starts, array $built = [], array $configured = []): FilterProjects
    {
        $steps = [];

        foreach ($built as $project) {
            $payload = json_encode(['project' => $project, 'task' => '7', 'step' => 'task', 'outcome' => 'passed', 'failure' => null], JSON_THROW_ON_ERROR);
            $steps[] = new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::BuildStepEnded, $payload), new DateTimeImmutable('2026-11-10T12:00:00+00:00'));
        }

        $ledger = self::createStub(Ledger::class);
        $ledger->method('readInOrder')->willThrowException(new LogicException('The filter must not read the whole ledger.'));
        $ledger->method('readOfKind')->willReturnCallback(static fn (LedgerEventKind $kind): RecordedEvents => new RecordedEvents(match ($kind) {
            LedgerEventKind::ReviewStarted => $starts,
            LedgerEventKind::BuildStepEnded => $steps,
            default => [],
        }));

        return new FilterProjects(ListedReviews::on($ledger), $this->configured($configured));
    }

    /**
     * @param list<string> $names
     */
    private function configured(array $names): ConfiguredProjects
    {
        $tiers = self::createStub(TierResolver::class);
        $tiers->method('projects')->willReturn(new ProjectNames(...$names));

        return new ConfiguredProjects($tiers, [] === $names ? [] : ['watched' => []]);
    }
}
