<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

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
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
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

        $content = $this->content->of($listed->project, $listed->head);
        if (!$content instanceof HeadDecisionContent) {
            return;
        }

        $decisions = ShownDecision::shownBy($content);
        if ([] !== $decisions && $this->authorship->isCreatedByDependencyBot(new ChangeId($listed->change))) {
            return;
        }

        // Before any question, because the answer to it counts on every head shown to keep the decision, also when its own record failed.
        $this->recordShown($listed, $decisions);

        // Not asked about a head the owner already decided, because an approval given before any question covers that head alone.
        if ($this->heads->ownerDecisionOn($listed) instanceof OwnerHeadDecision) {
            return;
        }

        foreach ($decisions as $decision) {
            if (!$this->heads->isOwnerDecisionAsked($listed, $decision->identity)) {
                $this->ask($listed, $decision);
            }
        }
    }

    /**
     * @param list<ShownDecision> $decisions
     *
     * @throws OwnerAskNotRecorded
     */
    private function recordShown(ListedHead $listed, array $decisions): void
    {
        $this->append($listed, LedgerEventKind::OwnerDecisionsShown, ['decisions' => array_column($decisions, 'identity')]);
    }

    // Recorded only after a write the forge took, so no ledger line names a question the pull request does not show.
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

        $this->append($listed, LedgerEventKind::OwnerAsked, [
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
