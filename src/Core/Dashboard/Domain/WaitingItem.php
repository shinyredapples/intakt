<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\OutageNotice;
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

    // The developer, because the builder's work on the task waits for the owner's decision; the label and the comment are named only once the hand-over recorded them (#1572, D3).
    public static function ofHandOver(HandOverItem $item): self
    {
        return new self(
            sprintf('Issue %d of %s was handed over to you (%s)', $item->task, $item->project, $item->cause->value),
            $item->completed
                ? 'Intakt stopped working on this task, labelled the issue and commented once why. A person decides what happens next.'
                : 'Intakt stopped working on this task, but the hand-over is not finished: the label or the comment is not written on the issue yet. The next rework request of its pull request finishes it. A person decides what happens next.',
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

    public function waitingFor(DateTimeImmutable $now): string
    {
        return 'Waiting '.new Elapsed($this->since, $now)->inWords();
    }
}
