<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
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
use Intakt\Plugin\Language\Contract\DependencyFinding;
use Symfony\Component\Lock\LockInterface;

// Asks about a decision on the first head that shows it, once per decision however many heads keep it. Only for a pull request handed to Intakt, because the loop asks the owner for its own, and never for a dependency bot's, whose one approval is asked at the end: docs/design/05-architecture/08-merge.md
final readonly class EarlyOwnerAsks implements EarlyOwnerAskRecovery
{
    public function __construct(
        private HandedOverChanges $handed,
        private WatchedHeads $heads,
        private DecisionHeads $content,
        private ChangeAuthorship $authorship,
        private PublicationHolds $holds,
        private OwnerAskText $text,
        private ForgeWrites $forge,
        private PublishedAnswers $answers,
        private Ledger $ledger,
    ) {
    }

    // The lock tried without waiting, because the watch tick has a time budget and the next pass asks again.
    public function recoverFor(string $project, OpenChange $change): void
    {
        $listed = new ListedHead($project, $change->id->value, $change->head->hash);
        if (!$this->handed->isHandedToIntakt($project, $change->id->value) || $this->heads->areOwnerDecisionsSettledAt($listed)) {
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
        if ($this->heads->areOwnerDecisionsSettledAt($listed)) {
            return;
        }

        $decisions = $this->decisionsAt($listed);

        // Not asked about a head the owner already decided, because an approval given before any question covers that head alone, nor about one that already has its request at the end, because one answer is enough.
        if ([] === $decisions || $this->heads->isOwnerInvolvedAt($listed)) {
            return;
        }

        if ($this->authorship->isCreatedByDependencyBot(new ChangeId($listed->change))) {
            // Recorded, because the next pass would otherwise ask the forge for the author again.
            $this->recordReading($listed, $decisions, ['author' => OutcomeCause::DependencyBot->value]);

            return;
        }

        foreach ($decisions as $decision) {
            if (!$this->heads->isOwnerDecisionAsked($listed, $decision->identity)) {
                $this->ask($listed, $decision);
            }
        }
    }

    // Read once per head and then taken from the ledger, because a pass whose question cannot be posted would otherwise run git and the dependency policy again. Recorded before any question and before the author is read, so neither failure costs a second reading. None for a head that cannot be read, which the next pass reads again.
    /**
     * @return list<ShownDecision>
     *
     * @throws OwnerAskNotRecorded
     */
    private function decisionsAt(ListedHead $listed): array
    {
        $recorded = $this->heads->ownerDecisionsReadAt($listed);
        if (null !== $recorded) {
            return array_map(ShownDecision::recorded(...), $recorded);
        }

        $content = $this->content->of($listed->project, $listed->head);
        if (!$content instanceof HeadDecisionContent) {
            return [];
        }

        $decisions = ShownDecision::shownBy($content);
        $this->recordReading($listed, $decisions);

        return $decisions;
    }

    /**
     * @param list<ShownDecision>   $decisions
     * @param array<string, string> $more
     *
     * @throws OwnerAskNotRecorded
     */
    private function recordReading(ListedHead $listed, array $decisions, array $more = []): void
    {
        $this->append($listed, LedgerEventKind::OwnerDecisionsShown, ['decisions' => array_map(static fn (ShownDecision $decision): array => $decision->fields(), $decisions), ...$more]);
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
        $asked = $this->answers->headAskedAbout(new ChangeId($listed->change), $decision->identity) ?? $head;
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

        $this->append(new ListedHead($listed->project, $listed->change, $asked->hash), LedgerEventKind::OwnerAsked, [
            'decision' => $decision->identity,
            'cause' => $decision->cause->value,
            'paths' => [...$decision->paths],
            'findings' => array_map(static fn (DependencyFinding $finding): array => ['subject' => $finding->subject, 'reason' => $finding->reason], $decision->findings),
        ]);
    }

    // Invalid UTF-8 substituted, because git allows any bytes in a file name and the line must still be written.
    /**
     * @param array<string, mixed> $fields
     *
     * @throws OwnerAskNotRecorded
     */
    private function append(ListedHead $listed, LedgerEventKind $kind, array $fields): void
    {
        $payload = json_encode(['project' => $listed->project, 'change' => $listed->change, 'head' => $listed->head, ...$fields], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        $result = $this->ledger->append(new LedgerEvent($kind, $payload));
        if (!$result->succeeded()) {
            throw OwnerAskNotRecorded::of($listed->head, (string) $result->failure);
        }
    }
}
