<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

enum ReworkRefusal: string
{
    case NotOpen = 'not_open';
    case NotOpenedByIntakt = 'not_opened_by_intakt';
    case NothingToRework = 'nothing_to_rework';
    case RunLimitReached = 'run_limit_reached';
    case ReviewBudgetReached = 'review_budget_reached';
    case Held = 'held';
    case PastSplitTier = 'past_split_tier';
    case AlreadyRunning = 'already_running';

    public function inWords(int $number, int $limit): string
    {
        return match ($this) {
            self::NotOpen => sprintf('pull request %d is not open', $number),
            self::NotOpenedByIntakt => sprintf('this install did not open pull request %d', $number),
            self::NothingToRework => sprintf('the current head of pull request %d has no red CI run, no review asking for changes and no send-back by the owner', $number),
            self::RunLimitReached => sprintf('pull request %d had its %d rework runs, so the task needs a person', $number, $limit),
            self::ReviewBudgetReached => sprintf('the head of pull request %d used the reviewed-head budget with a demonstrated tagged P1 open, so the task goes to the Maintainer', $number),
            self::Held => sprintf('the head of pull request %d is on hold, because its last rework left it unchanged waiting for a change outside it; a move of main releases it', $number),
            self::PastSplitTier => sprintf('the head of pull request %d is past the review size limit, so no run starts and the Maintainer splits the task', $number),
            self::AlreadyRunning => sprintf('a rework run of the head of pull request %d is still going, so no second one starts', $number),
        };
    }
}
