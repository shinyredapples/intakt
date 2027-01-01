<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\EarlyOwnerAskRecovery;
use Intakt\Core\Review\Contract\PublicationHolds;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ForgeWrites;
use Intakt\Plugin\Forge\Contract\HeadCondition;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\Forge\Contract\StatusPublication;
use Symfony\Component\Lock\LockInterface;

// Asks about a decision on the first head that shows it, once per decision however many heads keep it. Only for a pull request handed to Intakt, because the loop asks the owner for its own, and never for a dependency bot's, whose one approval is asked at the end: docs/design/05-architecture/08-merge.md
final readonly class EarlyOwnerAsks implements EarlyOwnerAskRecovery
{
    public function __construct(
        private HandedOverChanges $handed,
        private WatchedHeads $heads,
        private DecisionReadings $readings,
        private ChangeAuthorship $authorship,
        private PublicationHolds $holds,
        private OwnerAskText $text,
        private ForgeWrites $forge,
        private PublishedAnswers $answers,
    ) {
    }

    // The lock tried without waiting, because the watch tick has a time budget and the next pass asks again.
    public function recoverFor(string $project, OpenChange $change): void
    {
        $listed = new ListedHead($project, $change->id->value, $change->head->hash);
        if (!$this->handed->isHandedToIntakt($project, $change->id->value) || $this->heads->areOwnerDecisionsSettledAt($listed) || !$this->readings->isDueAt($listed)) {
            return;
        }

        $lock = $this->holds->tryToHold($project, $change->id->value);
        if (!$lock instanceof LockInterface) {
            return;
        }

        try {
            $this->askAbout($listed);
        } finally {
            $lock->release();
        }
    }

    // Under the change's publication lock, which every caller holds, because two askers of one decision would post it twice; read again there, because another may have asked since.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    public function askAbout(ListedHead $listed): void
    {
        if (!$this->heads->areOwnerDecisionsSettledAt($listed)) {
            $this->askAboutEach($listed, $this->readings->at($listed));
        }
    }

    // Settled again now that the head is read, because the owner may have decided on it or have its request already, or may have answered on the head this one only merges main into, and one answer is enough.
    /**
     * @param list<ShownDecision> $decisions
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    private function askAboutEach(ListedHead $listed, array $decisions): void
    {
        if ([] === $decisions || $this->heads->areOwnerDecisionsSettledAt($listed)) {
            return;
        }

        if ($this->authorship->isCreatedByDependencyBot(new ChangeId($listed->change))) {
            // Recorded, because the next pass would otherwise ask the forge for the author again.
            $this->readings->record($listed, $decisions, ['author' => OutcomeCause::DependencyBot->value]);

            return;
        }

        foreach ($decisions as $decision) {
            if (!$this->heads->isOwnerDecisionAsked($listed, $decision->identity)) {
                $this->ask($listed, $decision);
            }
        }
    }

    // Recorded only after a write the forge took, so no ledger line names a question the pull request does not show. With the head of the question already on the pull request, if any, because its record may have failed and the owner may have answered on that head since.
    /**
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ReviewTextHoldsSecret
     * @throws OwnerAskNotRecorded
     */
    private function ask(ListedHead $listed, ShownDecision $decision): void
    {
        $head = new CommitId($listed->head);
        $before = $this->answers->headAskedAbout(new ChangeId($listed->change), $decision->identity);
        // Encoded as a list, so no project or change name can end where another begins.
        $token = new ReviewToken('ask-'.hash('sha256', json_encode([$listed->project, strtolower(ChangeAddress::canonical($listed->change)), $decision->identity], JSON_THROW_ON_ERROR)));
        // No status and no review comment, because it judges no head; only while the head is current, because it names that head as the one to answer on.
        $question = new PublishedVerdict(
            $head,
            HeadStatus::Pending,
            'Waiting for the owner.',
            null,
            $token,
            $this->text->question($head, $decision),
            statusPublication: StatusPublication::Never,
            headCondition: HeadCondition::MustBeCurrent,
            askedDecision: $decision->identity,
        );

        if (!$this->forge->publishVerdict($listed->project, new ChangeId($listed->change), $question)) {
            return;
        }

        $this->readings->append(new ListedHead($listed->project, $listed->change, ($before ?? $head)->hash), LedgerEventKind::OwnerAsked, [
            ...$decision->fields(),
            'paths' => [...$decision->paths],
            // Marked, because this line then stands later than the question it records, and an answer between the two counts.
            ...$before instanceof CommitId ? ['posted_earlier' => true] : [],
        ]);
    }
}
