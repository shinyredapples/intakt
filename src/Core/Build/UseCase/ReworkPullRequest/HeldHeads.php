<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Contract\ReworkHolds;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// A hold is a rework_held row of exactly one head, and it stands until a rework_hold_released row names its id; both carry the pull request's rework subject, so the decision and the release read only that pull request's rows (docs/design/05-architecture/09-maintainer-agent.md).
final readonly class HeldHeads implements ReworkHolds
{
    // The only route a move of main releases into, because the unchanged head can only change through a build.
    public const string MERGE_MAIN = 'merge_main';

    public function __construct(
        private Ledger $ledger,
        private MainHead $main,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // With main's commit at the time, because only a later commit of main can release it; never the Developer's text, because it is untrusted and the row is read by people and models later.
    /**
     * @throws HoldNotRecorded
     */
    public function hold(ReworkRequest $request, PullRequestHead $head, HoldReason $reason): void
    {
        $main = $this->readableMainOf($request->project) ?? throw HoldNotRecorded::mainUnread($request->project);
        $payload = json_encode([
            'project' => $request->project,
            'number' => (string) $request->number,
            'change' => $head->change->value,
            'head' => $head->head->hash,
            'main' => $main->hash,
            'reason' => $reason->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $subject = ReworkRuns::subjectOfAddress($head->change->value);
        $lock = $this->locks->createLock($subject);

        // Under the lock the decision takes, so no decision reads the head as free and then counts a run for it after this hold is written; waited for, because the build already ran and its hold must not be lost.
        try {
            $acquired = $lock->acquire(true);
        } catch (LockAcquiringException $failure) {
            throw HoldNotRecorded::notAppended($request->project, $failure->getMessage());
        }

        if (!$acquired) {
            throw HoldNotRecorded::notAppended($request->project, 'the decision lock stayed busy');
        }

        try {
            $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReworkHeld, $payload, $subject));
        } finally {
            $this->unlocked($lock, $request->project);
        }

        if (!$appended->succeeded()) {
            throw HoldNotRecorded::notAppended($request->project, $appended->failure ?? 'no reason given');
        }
    }

    // Of exactly this head, so a new head of the pull request, a real change, is never held by a hold of an older one.
    public function isHeld(string $project, OpenChange $change): bool
    {
        $released = $this->releasedHoldsAbout($change->id->value);

        return array_any($this->holdsOf($project, $change), static fn (RecordedEvent $hold): bool => !in_array($hold->id->toRfc4122(), $released, true));
    }

    // The release of the newest hold of this head that no accepted run has spent yet, read under the decision lock, so only the one run it lets through merges main and a later run of the unchanged head cannot reuse it.
    public function unspentReleaseOf(string $project, OpenChange $change): ?string
    {
        $newest = array_last($this->holdsOf($project, $change));

        if (!$newest instanceof RecordedEvent) {
            return null;
        }

        $release = array_find(
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReworkHoldReleased, ReworkRuns::subjectOf($change))],
            static fn (RecordedEvent $release): bool => $newest->id->toRfc4122() === PayloadFields::of($release)->text('hold'),
        );

        if (!$release instanceof RecordedEvent) {
            return null;
        }

        $spent = array_any(
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReworkAccepted, ReworkRuns::subjectOf($change))],
            static fn (RecordedEvent $accepted): bool => $release->id->toRfc4122() === PayloadFields::of($accepted)->text('release'),
        );

        return $spent ? null : $release->id->toRfc4122();
    }

    public function releaseWhereMainMoved(string $project): void
    {
        $standing = $this->standingOf($project);

        // Before any forge read, because most ticks have no hold to check.
        if ([] === $standing) {
            return;
        }

        $main = $this->readableMainOf($project);

        if (!$main instanceof CommitId) {
            return;
        }

        foreach ($standing as $hold) {
            if (PayloadFields::of($hold)->text('main') !== $main->hash) {
                $this->release($project, $hold, $main);
            }
        }
    }

    private function readableMainOf(string $project): ?CommitId
    {
        try {
            return $this->main->of($project);
        } catch (ForgeReadFailed $failure) {
            $this->logger->warning('Main of project "{project}" could not be read, so its rework holds stay as they are: {reason}', ['project' => $project, 'reason' => $failure->getMessage()]);

            return null;
        }
    }

    /**
     * @return list<?string>
     */
    private function releasedHoldsAbout(string $change): array
    {
        return array_map(
            static fn (RecordedEvent $release): ?string => PayloadFields::of($release)->text('hold'),
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReworkHoldReleased, ReworkRuns::subjectOfAddress($change))],
        );
    }

    /**
     * @return list<RecordedEvent>
     */
    private function holdsOf(string $project, OpenChange $change): array
    {
        return array_values(array_filter(
            [...$this->ledger->readOfKindAbout(LedgerEventKind::ReworkHeld, ReworkRuns::subjectOf($change))],
            static function (RecordedEvent $hold) use ($project, $change): bool {
                $fields = PayloadFields::of($hold);

                return $project === $fields->text('project') && ChangeAddress::sameChange((string) $fields->text('change'), $change->id->value) && $change->head->hash === $fields->text('head');
            },
        ));
    }

    /**
     * @return list<RecordedEvent>
     */
    private function standingOf(string $project): array
    {
        $released = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::ReworkHoldReleased) as $release) {
            $released[(string) PayloadFields::of($release)->text('hold')] = true;
        }

        $standing = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::ReworkHeld) as $hold) {
            if ($project === PayloadFields::of($hold)->text('project') && !isset($released[$hold->id->toRfc4122()])) {
                $standing[] = $hold;
            }
        }

        return $standing;
    }

    // Checked again under the lock the rework decision takes, tried without waiting, so two ticks release a hold once and no decision reads a hold half released; a busy lock leaves it to the next tick.
    private function release(string $project, RecordedEvent $hold, CommitId $main): void
    {
        $change = (string) PayloadFields::of($hold)->text('change');
        $lock = $this->locks->createLock(ReworkRuns::subjectOfAddress($change));

        try {
            $acquired = $lock->acquire(false);
        } catch (LockAcquiringException $failure) {
            $this->leftStanding($project, $failure->getMessage());

            return;
        }

        if (!$acquired) {
            return;
        }

        try {
            if (!in_array($hold->id->toRfc4122(), $this->releasedHoldsAbout($change), true)) {
                $this->appendRelease($project, $hold, $main);
            }
        } finally {
            $this->unlocked($lock, $project);
        }
    }

    private function leftStanding(string $project, string $reason): void
    {
        $this->logger->warning('A rework hold of project "{project}" stays until the next tick: {reason}', ['project' => $project, 'reason' => $reason]);
    }

    private function appendRelease(string $project, RecordedEvent $hold, CommitId $main): void
    {
        $fields = PayloadFields::of($hold);
        $change = (string) $fields->text('change');
        $payload = json_encode([
            'project' => $project,
            'change' => $change,
            'head' => $fields->text('head'),
            'hold' => $hold->id->toRfc4122(),
            'main' => $main->hash,
            'route' => self::MERGE_MAIN,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::ReworkHoldReleased, $payload, ReworkRuns::subjectOfAddress($change)));

        if (!$appended->succeeded()) {
            $this->leftStanding($project, $appended->failure ?? 'no reason given');
        }
    }

    // Logged, because the release is already decided and the lock's own lifetime frees it.
    private function unlocked(LockInterface $lock, string $project): void
    {
        try {
            $lock->release();
        } catch (LockReleasingException $failure) {
            $this->logger->warning('The rework hold lock of project "{project}" was not given back and frees itself when it expires: {reason}', ['project' => $project, 'reason' => $failure->getMessage()]);
        }
    }
}
