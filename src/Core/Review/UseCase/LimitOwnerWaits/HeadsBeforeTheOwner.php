<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskStep;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictForTheLoop;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\Watcher\Contract\CiOfAskedHeads;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Core\Watcher\Contract\ListedHeads;
use Intakt\Core\Watcher\Contract\NewestCi;
use Intakt\Core\Watcher\Contract\OwedReads;
use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Which open heads are real waits for the merge approval, from Intakt's own records and no forge read, because it is asked under the lock every asker of the install shares: docs/design/05-architecture/08-merge.md
final readonly class HeadsBeforeTheOwner
{
    /**
     * @param array<int|string, mixed> $projects
     */
    public function __construct(
        private ListedHeads $listed,
        private WatchedHeads $heads,
        private CiOfAskedHeads $ci,
        private OwedReads $owed,
        private ParkedQuestions $questions,
        private ReviewRounds $rounds,
        private LaterRounds $later,
        private VerdictForTheLoop $verdicts,
        private Ledger $ledger,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    // From the requests and not from the places taken, because a request a verdict raised takes none and still waits for the owner once the head passed the rest. A question about a decision names no round, so it is never one of them.
    public function countWaiting(): int
    {
        $open = [];
        foreach (array_keys($this->projects) as $project) {
            foreach ($this->listed->openHeadsOf((string) $project) as $listed) {
                $open[$this->keyOf($listed)] = $listed;
            }
        }

        // The pull requests with a request first, because only those cost a look at their lines.
        return count(array_filter(array_intersect_key($open, $this->requested()), fn (ListedHead $listed): bool => $this->hasItsRequest($listed) && $this->isWaiting($listed)));
    }

    // Whether the head will still come to ask, because one that never does, or whose project Intakt watches no longer, would hold its turn for good.
    public function willStillAsk(ListedHead $listed): bool
    {
        if (!array_key_exists($listed->project, $this->projects)) {
            return false;
        }

        $approved = $this->judgedAt($listed);

        return $this->listed->headOf($listed->project, $listed->change) === $listed->head
            && !$this->hasItsRequest($listed)
            && $approved instanceof ReviewRound
            && ($this->later->leaveAnotherLookAt($approved) || (!$approved->publishedAt() instanceof DateTimeImmutable && !$approved->hasStaleVerdicts()));
    }

    // Encoded as a list, so no project name can end where the address begins. Without the head, because a clean merge of main waits on the request of the head it was made on.
    private function keyOf(ListedHead $listed): string
    {
        return json_encode([$listed->project, ChangeAddress::canonical($listed->change)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @return array<string, true>
     */
    private function requested(): array
    {
        $requested = [];
        foreach ($this->ledger->readOfKind(LedgerEventKind::OwnerAsked) as $line) {
            $fields = PayloadFields::of($line);
            if (!$fields->lacks('round')) {
                $requested[$this->keyOf(new ListedHead($fields->text('project') ?? '', $fields->text('change') ?? '', $fields->text('head') ?? ''))] = true;
            }
        }

        return $requested;
    }

    private function hasItsRequest(ListedHead $listed): bool
    {
        return true === $this->heads->protectedAskAt($listed->project, $listed->change, $listed->head)?->isRequest();
    }

    private function isWaiting(ListedHead $listed): bool
    {
        return ProtectedAskState::Open === $this->heads->protectedAskStateAt($listed->project, $listed->change, $listed->head)
            && !$this->isParkedOnAQuestion($listed)
            && !$this->waitsForCi($listed)
            && $this->passedItsReviews($listed);
    }

    private function isParkedOnAQuestion(ListedHead $listed): bool
    {
        return array_any($this->questions->headsOf($listed->project), static fn (PullRequestHead $parked): bool => $parked->head->hash === $listed->head && ChangeAddress::sameChange($parked->change->value, $listed->change));
    }

    // Pending only while the watcher still owes the read, because no line says that CI turned green.
    private function waitsForCi(ListedHead $listed): bool
    {
        return match ($this->ci->newestSinceItWasReady($listed)) {
            NewestCi::Red => !$this->listed->wasReadGreen($listed),
            NewestCi::Pending => $this->owed->isOwedOn($listed),
            null => false,
        };
    }

    // True for a head without any round, because a wait nobody can classify counts; false while a review runs or a reviewer asks for changes, because the owner cannot act on that head yet.
    private function passedItsReviews(ListedHead $listed): bool
    {
        if ([] === $this->roundsAt($listed)) {
            return true;
        }

        $judged = $this->judgedAt($listed);
        if (!$judged instanceof ReviewRound || $this->later->endTheWaitOf($judged) || $this->later->holdOn($judged) instanceof OwnerAskStep) {
            return false;
        }

        $publication = $this->verdicts->publicationOf($judged);

        return HeadStatus::Success === $publication->verdict->status && !$publication->isOutvoted;
    }

    private function judgedAt(ListedHead $listed): ?ReviewRound
    {
        return array_find($this->roundsAt($listed), static fn (ReviewRound $round): bool => RoundState::Judged === $round->state());
    }

    /**
     * @return list<ReviewRound>
     */
    private function roundsAt(ListedHead $listed): array
    {
        return array_values(array_filter($this->rounds->ofEverySpelling($listed->project, $listed->change), static fn (ReviewRound $round): bool => $round->headHash() === $listed->head));
    }
}
