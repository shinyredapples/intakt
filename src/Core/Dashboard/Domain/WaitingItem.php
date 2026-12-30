<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\HeldBy;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The character is the role who keeps the item's part of the loop running, so the card shows who waits on the owner.
#[Exclude]
final readonly class WaitingItem
{
    public function __construct(
        public string $lead,
        public string $consequence,
        public DateTimeImmutable $since,
        public string $linkLabel,
        public ?string $link,
        public string $linkOutcome,
        public Character $character,
        public ?string $project = null,
    ) {
    }

    // The developer, because the builder's work on the task waits for the owner's decision.
    public static function ofHandOver(HandOverItem $item): self
    {
        return new self(
            sprintf('Issue %d of %s was handed over to you (%s)', $item->task, $item->project, $item->cause->value),
            $item->completedAt instanceof DateTimeImmutable
                ? 'Intakt stopped working on this task, labelled the issue and commented once why. A person decides what happens next.'
                : 'Intakt stopped working on this task, but the hand-over is not finished: Intakt has not confirmed that it labelled the issue and commented on it, so the label or the comment may be missing. Intakt tries again on the next rework request of its pull request.',
            $item->since,
            'See the task on the board',
            null,
            'Shows the task\'s cards on the board. This card leaves when the task is built again.',
            Character::Developer,
            $item->project,
        );
    }

    public static function ofOutage(OutageNotice $notice, ?string $statusPage): self
    {
        $account = $notice->account->key();
        $since = $notice->lastReadingAt->format('Y-m-d H:i');

        return new self(
            'No usage of account '.$account.' has been read since '.$since.' UTC',
            'Until a reading arrives, the budget guard starts at most one call at a time on this account, and none while any of its five-hour or weekly windows that has not reset yet stands at its limit, so builds queue.',
            $notice->noticedAt,
            null === $statusPage ? 'See the queue on the board' : 'Open the provider\'s status page',
            $statusPage,
            (null === $statusPage ? 'Shows the build queue on the board.' : 'Shows whether the provider reports trouble.').' This card leaves when readings return.',
            Character::Maintainer,
        );
    }

    // The Maintainer, because a drain belongs to an update of the install; it waits from the moment it became a notice, not from the drain's start.
    public static function ofLongDrain(DrainNotice $notice): self
    {
        $end = $notice->until instanceof DateTimeImmutable
            ? 'until the drain ends at '.$notice->until->format('Y-m-d H:i').' UTC'
            : 'until the drain is lifted, by the deploy that placed it or by intakt:undrain';

        return new self(
            'A drain has held new builds since '.$notice->placedAt->format('Y-m-d H:i').' UTC, more than two hours',
            'No free build slot takes a task '.$end.'; builds already running finish, and so do review rounds already started. Once a deploy finds the install idle, it holds new review rounds back until the drain is lifted, by that deploy or by intakt:undrain. A drain is meant to let work finish before an update, so check whether the update it was placed for has stalled.',
            $notice->noticedAt,
            'See the queue on the board',
            null,
            'Shows the build queue, which waits while the drain lasts. This card leaves when the drain ends.',
            Character::Maintainer,
        );
    }

    // The Maintainer, because it owns the stall check of every blocker; it waits from the moment the check raised it, not from the green one.
    public static function ofStalledBlocker(StalledBlocker $stalled): self
    {
        [$holder, $state, $outcome] = match ($stalled->hold->by) {
            HeldBy::Finding => ['an open finding: '.$stalled->hold->finding, 'the finding is still open', 'Shows the finding and the change it holds.'],
            HeldBy::MissingApproval => ['a missing approval', 'its current version has no approval yet (from a review, or from you when it changes protected files)', 'Shows the reviews so far and the change that waits for approval.'],
            HeldBy::RedCheck => ['a red check', 'a check has failed or was cancelled since', 'Shows the check that is red.'],
        };

        return new self(
            sprintf('Blocker %s of %s is held by %s', $stalled->name(), $stalled->project, $holder),
            'This pull request fixes a gate that fails on main, so other pull requests wait for it. Its CI turned green at '.$stalled->greenAt->format('Y-m-d H:i').' UTC, '.$state.', and no review, build or CI run is working on it.',
            $stalled->since,
            'Open the pull request',
            $stalled->change,
            $outcome.' This card leaves when the pull request merges or closes, when work on it goes on, or once nothing holds it any more.',
            Character::Maintainer,
            $stalled->project,
        );
    }

    // The Security engineer, because it owns an advisory blocker from the audit finding to the merge; it waits from the first filing.
    public static function ofAdvisoryBlocker(AdvisoryAlert $alert): self
    {
        return new self(
            sprintf('Advisory blocker #%d of %s waits for a repair', $alert->issue, $alert->project),
            'Packages that main locks have security advisories, so the audit gate can fail on every pull request. No build starts by itself. A repair you start yourself needs no free build slot.',
            $alert->since,
            'Open the issue',
            $alert->address,
            'Shows the packages to update and their advisories. This card leaves once Intakt sees that the issue is closed.',
            Character::SecurityEngineer,
            $alert->project,
        );
    }

    public function waitingFor(DateTimeImmutable $now): string
    {
        return 'Waiting '.new Elapsed($this->since, $now)->inWords();
    }
}
