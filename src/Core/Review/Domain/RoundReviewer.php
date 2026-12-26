<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\ReviewCeiling;
use Intakt\Core\Review\Contract\Substitution;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity]
#[ORM\Table(name: 'round_reviewer')]
#[ORM\Index(name: 'round_reviewer_round', columns: ['round_id'])]
final class RoundReviewer implements HasPlace
{
    public const int REVIEW_CEILING_SECONDS = ReviewCeiling::SECONDS;
    public const string REVIEW_CEILING = 'PT'.self::REVIEW_CEILING_SECONDS.'S';

    // Stored as the blocked reviewer's reason and not as a state of its own, because an earlier release could not read a new state after a rollback.
    public const string HEAD_REPLACED = 'a newer push replaced the head under review';

    private const int FAILURE_LENGTH = 255;
    private const string CUT_MARK = '...';

    #[ORM\Column(length: 255)]
    private readonly string $roleName;

    #[ORM\Column(type: 'text')]
    private readonly string $rolePrompt;

    #[ORM\Column(length: 16, enumType: Tier::class)]
    private readonly Tier $tier;

    #[ORM\Column(length: 16, enumType: ReviewerState::class)]
    private ReviewerState $state = ReviewerState::Queued;

    #[ORM\Column(type: 'utc_datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $startedAt = null;

    // How often a stopped worker's reviewer was started again; a rate limit or a held hold never counts, so they cannot use up the one retry.
    #[ORM\Column(options: ['default' => 0])]
    private int $restarts = 0;

    // New at every start, because the store refuses a conversation that was already started and a retried reviewer begins afresh; it also tells a worker whose reviewer another worker started again that the row is no longer its own.
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?UuidV7 $conversationId = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $verdict = null;

    #[ORM\Column(length: self::FAILURE_LENGTH, nullable: true)]
    private ?string $failure = null;

    // The agent's own session, kept across an interruption so the review can resume where it stopped; cleared only when a new attempt follows a real failure.
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $agentSessionId = null;

    // The key of the account whose CLI holds that session, because a resume is sent only there; another account's CLI would not find it.
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $agentSessionAccount = null;

    // Shown on the card only, because an outage is a wait and no limit may count it.
    #[ORM\Column(options: ['default' => 0])]
    private int $interruptions = 0;

    // The provider that reviewed in this reviewer's place; set means a catch-up review is owed, because another vendor reviewed; a move to another account of the same vendor never sets it.
    #[ORM\Column(length: 32, nullable: true, enumType: Provider::class)]
    private ?Provider $substitute = null;

    // The async queue row whose consumer took the current attempt, so a startup recovery that proves that very delivery abandoned ends this hold and no other; null for a direct call and for holds taken before it was kept, which keep the ceiling.
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $deliveryId = null;

    // The conversation of the attempt that delivery took, because an earlier-release consumer starts a new attempt without knowing delivery_id, which then still names the delivery of the attempt before; a start time would not tell two attempts of one stored second apart.
    #[ORM\Column(type: 'uuid', nullable: true)]
    private ?UuidV7 $deliveryConversationId = null;

    // When a startup recovery ended the hold, so the next delivery counts the worker as stopped at once instead of waiting out the ceiling.
    #[ORM\Column(type: 'utc_datetime_immutable', nullable: true)]
    private ?DateTimeImmutable $holdEndedAt = null;

    // Set when the vendor found the reviewer's own model out in the current attempt, so the round's other reviewers do not wait for it while it waits for them; every start clears it, because the model may be served again.
    #[ORM\Column(options: ['default' => false])]
    private bool $needsSubstitute = false;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        private readonly UuidV7 $id,
        #[ORM\ManyToOne(targetEntity: ReviewRound::class, inversedBy: 'reviewers')]
        #[ORM\JoinColumn(nullable: false)]
        private readonly ReviewRound $round,
        PanelReviewer $member,
        // Kept apart from the id, because a UUIDv7 id follows the wall clock, which can step back between two reviewers of one panel.
        #[ORM\Column(name: 'panel_position', options: ['default' => 0])]
        private readonly int $position,
    ) {
        $this->roleName = $member->role->name;
        $this->rolePrompt = $member->role->prompt;
        $this->tier = $member->model->tier;
    }

    // The id breaks a tie, because every reviewer stored before migration Version20261123100000 is at position 0.
    public function panelOrder(self $other): int
    {
        return [$this->position, $this->id->toBinary()] <=> [$other->position, $other->id->toBinary()];
    }

    public function recordStart(DateTimeImmutable $now): void
    {
        $this->startedAt = $now;
        $this->needsSubstitute = false;
        $this->conversationId = new UuidV7(UuidV7::generate($now));
    }

    public function recordRestart(): void
    {
        ++$this->restarts;
        $this->agentSessionId = null;
        $this->agentSessionAccount = null;
    }

    // Only a running reviewer is held; every attempt names its own delivery, also none, so a recovery of the delivery behind an earlier attempt cannot end this one's hold.
    public function recordHolder(?string $deliveryId): void
    {
        if (ReviewerState::Running !== $this->state) {
            return;
        }

        $this->deliveryId = $deliveryId;
        $this->deliveryConversationId = null === $deliveryId ? null : $this->conversationId;
        $this->holdEndedAt = null;
    }

    // Only the attempt this very delivery took, so the hold of a live consumer or of an attempt taken since stays; an attempt whose conversation differs from the one stored with the delivery was taken since, by an earlier-release consumer. A hold that names no delivery keeps its ceiling: an earlier-release consumer may still run it during an update while a duplicate delivery of the same reviewer is given back, and nothing proves which one held it.
    public function endHoldOf(string $deliveryId, DateTimeImmutable $now): void
    {
        if (ReviewerState::Running === $this->state && $deliveryId === $this->deliveryId && $this->isAttemptOfTheDelivery()) {
            $this->holdEndedAt = $now;
        }
    }

    // The delivery that took the current attempt, or null when none did or the attempt was started since, so a worker that starts its own attempt over can carry its hold along.
    public function holdingDelivery(): ?string
    {
        return $this->isAttemptOfTheDelivery() ? $this->deliveryId : null;
    }

    public function recordSubstituteNeeded(): void
    {
        $this->needsSubstitute = true;
    }

    public function recordInterruption(): void
    {
        ++$this->interruptions;
    }

    public function recordAgentSession(string $agentSessionId, ?string $account): void
    {
        $this->agentSessionId = $agentSessionId;
        $this->agentSessionAccount = $account;
    }

    public function recordVerdict(string $verdictJson, ?Provider $substitute): void
    {
        $this->verdict = $verdictJson;
        $this->substitute = $substitute;
    }

    // Cut, because a reason can list as many ids as the reviewer named and a longer value fails the write on MySQL and PostgreSQL, leaving the reviewer running.
    public function recordFailure(string $failure): void
    {
        if (strlen($failure) <= self::FAILURE_LENGTH) {
            $this->failure = $failure;

            return;
        }

        $this->failure = mb_strcut($failure, 0, self::FAILURE_LENGTH - strlen(self::CUT_MARK), 'UTF-8').self::CUT_MARK;
    }

    public function id(): UuidV7
    {
        return $this->id;
    }

    public function round(): ReviewRound
    {
        return $this->round;
    }

    public function roleName(): string
    {
        return $this->roleName;
    }

    public function rolePrompt(): string
    {
        return $this->rolePrompt;
    }

    public function tier(): Tier
    {
        return $this->tier;
    }

    public function state(): ReviewerState
    {
        return $this->state;
    }

    public function hasStarted(): bool
    {
        return $this->state->hasStarted();
    }

    public function isFinished(): bool
    {
        return $this->state->isFinished();
    }

    // On the stored values too, because a read of the panel's columns must judge the end as a loaded reviewer does.
    public static function isEndOfReplacedHead(ReviewerState $state, ?string $failure): bool
    {
        return ReviewerState::Blocked === $state && self::HEAD_REPLACED === $failure;
    }

    public function endedWithReplacedHead(): bool
    {
        return self::isEndOfReplacedHead($this->state, $this->failure);
    }

    // Null unless running, because only a reviewer a worker is reviewing is held by one; a hold a recovery ended is over from then on. An end stored beside another conversation belongs to an attempt before: an earlier-release consumer starts a new attempt without knowing the column, and its hold must keep the full ceiling. Told apart by the conversation and not by comparing the end with the start, because a clock that steps back between the take and the recovery stores an end before the start of the very attempt it ended.
    public function heldUntil(): ?DateTimeImmutable
    {
        if (ReviewerState::Running !== $this->state || !$this->startedAt instanceof DateTimeImmutable) {
            return null;
        }

        $ceiling = $this->startedAt->add(new DateInterval(self::REVIEW_CEILING));

        if (!$this->holdEndedAt instanceof DateTimeImmutable || !$this->isAttemptOfTheDelivery()) {
            return $ceiling;
        }

        return min($ceiling, $this->holdEndedAt);
    }

    // Over whatever the clock says, because a clock that steps back after the recovery would put the stored end ahead of now and bring the ended hold back.
    public function holdHasEnded(): bool
    {
        return ReviewerState::Running === $this->state && $this->holdEndedAt instanceof DateTimeImmutable && $this->isAttemptOfTheDelivery();
    }

    // The hold is the review's ceiling too, because a result after it would land on a reviewer any redelivery may already treat as stopped.
    public function isHeldAt(DateTimeImmutable $now): bool
    {
        $heldUntil = $this->heldUntil();

        return !$this->holdHasEnded() && $heldUntil instanceof DateTimeImmutable && $heldUntil > $now;
    }

    // Also while running, because a worker whose hold is over counts as stopped.
    public function awaitsAWorkerAt(DateTimeImmutable $now): bool
    {
        return !$this->isFinished() && !$this->isHeldAt($now);
    }

    public function agentSessionId(): ?string
    {
        return $this->agentSessionId;
    }

    public function agentSessionAccount(): ?string
    {
        return $this->agentSessionAccount;
    }

    public function interruptions(): int
    {
        return $this->interruptions;
    }

    public function hasRestarted(): bool
    {
        return $this->restarts > 0;
    }

    public function isSameAttemptAs(self $taken): bool
    {
        return $this->conversationId?->equals($taken->conversationId) ?? false;
    }

    /**
     * @throws ReviewerNotStarted
     */
    public function conversationId(): UuidV7
    {
        return $this->conversationId ?? throw ReviewerNotStarted::for($this->id->toRfc4122());
    }

    public function verdictJson(): ?string
    {
        return $this->verdict;
    }

    public function substitute(): ?Provider
    {
        return $this->substitute;
    }

    public function owesCatchUp(): bool
    {
        return $this->substitute instanceof Provider;
    }

    public function needsSubstitute(): bool
    {
        return $this->needsSubstitute;
    }

    // Allowed only once the need is recorded, because the round then decided the reviewer's turn on the others' answers.
    public function substitution(): Substitution
    {
        return $this->needsSubstitute ? Substitution::Allowed : Substitution::NotYet;
    }

    // Handed back until the round's other reviewers have answered; a running one that needs a substitute has its turn.
    public function waitsForASubstitute(): bool
    {
        return $this->needsSubstitute && ReviewerState::Queued === $this->state;
    }

    public function failure(): ?string
    {
        return $this->failure;
    }

    public function place(): string
    {
        return $this->state->value;
    }

    public function moveTo(string $place): void
    {
        $this->state = ReviewerState::from($place);
    }

    private function isAttemptOfTheDelivery(): bool
    {
        return $this->deliveryConversationId?->equals($this->conversationId) ?? false;
    }
}
