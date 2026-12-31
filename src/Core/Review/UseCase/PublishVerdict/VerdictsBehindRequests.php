<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PostedOwnerRequest;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;

// Asked before a request is posted or recorded, because a worker can stop between the forge's write and the ledger line, and the next one may hold another verdict than the one the posted request quotes.
final readonly class VerdictsBehindRequests
{
    public function __construct(
        private PublishedAnswers $answers,
        private ReviewRounds $rounds,
        private VerdictNeeds $needs,
    ) {
    }

    // Encoded as a list, so no reviewer's role can end where another part begins.
    public static function keyOf(AskAboutVerdict $verdict): string
    {
        return hash('sha256', json_encode([$verdict->roundId, $verdict->need->value, $verdict->role], JSON_THROW_ON_ERROR));
    }

    // The verdict the head's one request is about: the one behind the posted request, or the arrived one while none is posted. Null for a posted request that names no verdict of the head, because its comment never mentions the arrived one; also for a key no verdict has, because someone with write access can edit the comment. Without the reason, because the part that quotes it is on the forge already.
    /**
     * @throws ForgeRateLimited
     * @throws ForgeWriteFailed
     */
    public function ofTheRequestAbout(ListedHead $listed, ?AskAboutVerdict $arrived = null): ?AskAboutVerdict
    {
        $posted = $this->answers->requestPostedAbout(new ChangeId($listed->change), new CommitId($listed->head));

        return $posted instanceof PostedOwnerRequest
            ? array_find($this->verdictsAt($listed), static fn (AskAboutVerdict $verdict): bool => self::keyOf($verdict) === $posted->raisedBy)?->withoutReason()
            : $arrived;
    }

    // Withdrawn rounds too, because the posted request still quotes their verdicts.
    /**
     * @return list<AskAboutVerdict>
     */
    private function verdictsAt(ListedHead $listed): array
    {
        $ofHead = array_filter($this->rounds->ofEverySpelling($listed->project, $listed->change), static fn (ReviewRound $round): bool => $round->headHash() === $listed->head);

        return array_merge([], ...array_map($this->verdictsOf(...), array_values($ofHead)));
    }

    // With the security review's disagreement, because no reviewer of the round stores it.
    /**
     * @return list<AskAboutVerdict>
     */
    private function verdictsOf(ReviewRound $round): array
    {
        $ofReviewers = array_map($this->needs->requestOf(...), [...$round->reviewers()]);

        return [
            ...array_values(array_filter($ofReviewers, static fn (?AskAboutVerdict $verdict): bool => $verdict instanceof AskAboutVerdict)),
            new AskAboutVerdict($round->id()->toRfc4122(), $round->identity()->commits->head, VerdictNeed::SecurityDisagreement),
        ];
    }
}
