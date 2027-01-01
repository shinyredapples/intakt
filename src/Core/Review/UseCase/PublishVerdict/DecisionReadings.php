<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Merge\Contract\LandingBoards;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadBases;

// Read once per head and then taken from the ledger, because a pass whose question cannot be posted would otherwise run git and the dependency policy again. Recorded before any question and before the author is read, so neither failure costs a second reading.
final readonly class DecisionReadings
{
    public function __construct(
        private WatchedHeads $heads,
        private DecisionHeads $content,
        private HeadBases $bases,
        private LandingBoards $landing,
        private Ledger $ledger,
        private UnreadHeads $unread,
        // Null in a test without the container, so the shapes Redaction knows are still redacted.
        private ?Redactor $redactor = null,
    ) {
    }

    // For the watcher's pass alone, because the publication of a review reads the head whatever the wait says: the owner would otherwise be asked about a routine change as an unread one.
    public function isDueAt(ListedHead $listed): bool
    {
        return $this->unread->isDue($listed);
    }

    // None for a head that cannot be read yet, which a later pass reads again.
    /**
     * @return list<ShownDecision>
     *
     * @throws ChangeNotFound
     * @throws ForgeRateLimited
     * @throws ForgeReadFailed
     * @throws OwnerAskNotRecorded
     */
    public function at(ListedHead $listed): array
    {
        $recorded = $this->heads->ownerDecisionsReadAt($listed);
        if (null !== $recorded) {
            return array_map(ShownDecision::recorded(...), $recorded);
        }

        [$change, $head] = [new ChangeId($listed->change), new CommitId($listed->head)];
        // Never the merge of main a landing turn made, because the owner answers on the head it was made of, and a question's comment would end the landing as an edit.
        if (!$this->landing->of($listed->project)->reviewedHeadOf($change, $head)->equals($head)) {
            return [];
        }

        $content = $this->content->of($listed->project, $listed->head, $this->bases->newestMainIn($listed->project, $change, $head)->hash);
        if (!$content instanceof HeadDecisionContent) {
            $this->unread->wait($listed);

            return [];
        }

        // Beside the head's own decisions, because the merge can give the same change another digest and the owner's answer on the merged head then still holds.
        return $this->record($listed, ShownDecision::shownBy($content), null === $content->cleanMergeOf ? [] : ['clean_merge_of' => $content->cleanMergeOf]);
    }

    // Redacted first and returned as recorded, because the names and reasons are the pull request's own words, no ledger line is ever removed, and the question must read alike on every pass.
    /**
     * @param list<ShownDecision>   $decisions
     * @param array<string, string> $more
     *
     * @return list<ShownDecision>
     *
     * @throws OwnerAskNotRecorded
     */
    public function record(ListedHead $listed, array $decisions, array $more = []): array
    {
        $redacted = array_map(fn (ShownDecision $decision): ShownDecision => $decision->redactedWith($this->redacted(...)), $decisions);
        $this->append($listed, LedgerEventKind::OwnerDecisionsShown, ['decisions' => array_map(static fn (ShownDecision $decision): array => $decision->fields(), $redacted), ...$more]);

        return $redacted;
    }

    // Invalid UTF-8 substituted, because git allows any bytes in a file name and the line must still be written.
    /**
     * @param array<string, mixed> $fields
     *
     * @throws OwnerAskNotRecorded
     */
    public function append(ListedHead $listed, LedgerEventKind $kind, array $fields): void
    {
        $payload = json_encode(['project' => $listed->project, 'change' => $listed->change, 'head' => $listed->head, ...$fields], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
        $result = $this->ledger->append(new LedgerEvent($kind, $payload));
        if (!$result->succeeded()) {
            throw OwnerAskNotRecorded::of($listed->head, (string) $result->failure);
        }
    }

    private function redacted(string $text): string
    {
        return $this->redactor?->redact($text) ?? new Redaction()->redact($text);
    }
}
