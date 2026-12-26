<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\RetryReview;

use Intakt\Core\Platform\Contract\ReportableFailure;
use Intakt\Core\Review\Contract\HeadVerdict;
use Intakt\Plugin\Forge\Contract\OpenChange;
use RuntimeException;

final class ReviewRetryRefused extends RuntimeException implements ReportableFailure
{
    public static function notOpen(string $change): self
    {
        return new self(sprintf('No watched project lists %s as an open pull request, so no round starts.', $change));
    }

    /**
     * @param list<string> $projects
     */
    public static function ambiguous(string $change, array $projects): self
    {
        return new self(sprintf('The open pull request %s is listed by more than one watched project (%s), so no round starts.', $change, implode(', ', $projects)));
    }

    public static function headMoved(OpenChange $open, string $head): self
    {
        return new self(sprintf('The head of %s is %s, not %s, so no round starts.', $open->id->value, $open->head->hash, $head));
    }

    public static function verdictStands(OpenChange $open, HeadVerdict $verdict): self
    {
        return new self(sprintf('Head %s of %s has %s, so no round starts: a retry replaces only a head without a published verdict or with error.', $open->head->hash, $open->id->value, $verdict->describe()));
    }

    public static function noRoundStarted(OpenChange $open): self
    {
        return new self(sprintf('The watcher has started no round on head %s of %s, so there is none to retry; it starts the first one once the head is due.', $open->head->hash, $open->id->value));
    }

    public static function roundRunning(OpenChange $open, string $round): self
    {
        return new self(sprintf('Review round %s on head %s of %s has not ended, so no round starts; retry once it has ended.', $round, $open->head->hash, $open->id->value));
    }

    public static function verdictPublishedSince(OpenChange $open): self
    {
        return new self(sprintf('A verdict on head %s of %s was published before the fresh round could start, so none started.', $open->head->hash, $open->id->value));
    }

    public static function headInWork(OpenChange $open): self
    {
        return new self(sprintf('The watcher is working on head %s of %s right now, so no round starts; try again in a moment.', $open->head->hash, $open->id->value));
    }

    // Points to the list instead of quoting the reason, because that list is where the head stays and shows it whole.
    public static function headNotBooted(OpenChange $open): self
    {
        return new self(sprintf('Head %s of %s did not pass its boot, so no round starts and the head is with the Maintainer; `php bin/console intakt:lanes:handed-over` shows the reason.', $open->head->hash, $open->id->value));
    }

    public static function listingInProgress(string $project): self
    {
        return new self(sprintf('A listing of project "%s" is running, so no round starts; try again in a moment.', $project));
    }
}
