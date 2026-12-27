<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\HandBudgetHeadToLanding;

// Recorded for a head left out too, because its review sends it back as soon as it is known that landing does not get it.
enum BudgetHeadOutcome: string
{
    case HandedToLanding = 'handed_to_landing';
    // Not landed, because another loop builds and merges the changes of a project Intakt only reviews.
    case OnlyReviewed = 'only_reviewed';
    case VerdictsWithdrawn = 'verdicts_withdrawn';
    // Also by a newer round of the same head, because that round's own outcome then decides.
    case Replaced = 'replaced';
    case OwnerFindingOpen = 'owner_finding_open';
    // Kept out here although landing refuses it too, because a head that cannot land should not take a turn in the queue.
    case SentBackByTheOwner = 'sent_back_by_the_owner';
    case WithTheMaintainer = 'with_the_maintainer';
    // An escalation without an answer in time may still hold the head, so landing never gets it on a guess.
    case EscalationPending = 'escalation_pending';
    // Delivered so long after the publication that the review may already have sent the head back to its builder, or the watcher never read the owner's decision in time.
    case Overdue = 'overdue';
}
