<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\FileBudgetFollowUp;

use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\ConfiguredRepositories;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// After the landing and not with the hand-over to it, because a landing that is refused leaves the findings with the pull request.
#[AsCommandHandler]
final readonly class FileBudgetFollowUpHandler
{
    // Past this a failure reaches the failure transport, because by then a person has to see it.
    private const string RETRIED_FOR = '1 hour';

    public function __construct(
        private ReviewRounds $rounds,
        private RoundLedgerReading $ledger,
        private StoredFindings $findings,
        private WorkSource $tasks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ConfiguredRepositories $repositories,
    ) {
    }

    public function __invoke(ChangeLanded $landed): void
    {
        $round = $this->roundThatSent($landed);
        $judged = $round instanceof ReviewRound ? $this->ledger->judgeDoneOf($round->id()->toRfc4122()) : null;

        if (!$round instanceof ReviewRound || BudgetOutcome::Merge !== $judged?->budget) {
            return;
        }

        $this->file($landed, $this->openFindingsOf($round, $judged));
    }

    // The latest round only for a landing that names none (a person handed the head over, or the release before queued it or started its attempt again) or names a round of another head, because the queue tells a head that release replaced after a rollback only by its ready time in whole seconds. Read through ??, because a message of that release comes back without the property.
    private function roundThatSent(ChangeLanded $landed): ?ReviewRound
    {
        $named = $landed->sentByRound ?? null;
        $round = null === $named ? null : $this->rounds->stored($named);

        return $round?->headHash() === $landed->reviewedHead ? $round : $this->rounds->latestJudgedAt($landed->project, $landed->change, $landed->reviewedHead);
    }

    // The findings as reported and not the merged act list, because an entry that merged two of them shows the text of one; what the verdict step rejected or left unmarked is open for nobody.
    /**
     * @return list<Finding>
     */
    private function openFindingsOf(ReviewRound $round, VerdictStepDone $judged): array
    {
        return array_values(array_filter(
            $this->findings->reportedIn($round),
            static fn (Finding $finding): bool => $judged->act->contains($finding->id) || $judged->followUps->contains($finding->id),
        ));
    }

    /**
     * @param list<Finding> $open
     */
    private function file(ChangeLanded $landed, array $open): void
    {
        try {
            $this->confirmRepository($landed);
            $number = $this->tasks->fileFollowUp($landed->project, BudgetFollowUpText::of($landed, $open));
        } catch (ForgeRateLimited $limit) {
            throw FollowUpNotFiled::untilReset($limit, $landed->change, $this->clock->now());
        } catch (ForgeReadFailed|ForgeWriteFailed $failed) {
            throw $this->clock->now() < $landed->landedAt->modify('+'.self::RETRIED_FOR) ? FollowUpNotFiled::because($failed, $landed->change) : $failed;
        }

        $this->logger->info('The findings left open on {change} at its review budget are in follow-up task #{number}.', ['change' => $landed->change, 'number' => $number, 'project' => $landed->project]);
    }

    // On every delivery and before any forge call, because the filing writes to the repository the project names now, and one pointed elsewhere since the landing would show the findings of the first repository in the second.
    /**
     * @throws ForgeReadFailed
     */
    private function confirmRepository(ChangeLanded $landed): void
    {
        $named = $this->repositories->nameOf($landed->project);

        if (null === $named || strtolower($named) !== ChangeAddress::repository($landed->change)) {
            throw new ForgeReadFailed(sprintf('Project "%s" names %s now, not the repository %s landed in.', $landed->project, $named ?? 'no GitHub repository', $landed->change));
        }
    }
}
