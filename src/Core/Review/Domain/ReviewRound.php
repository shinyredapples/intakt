<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Review\Contract\FinishedState;
use Intakt\Core\Review\Contract\IdentityField;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\RecordedIdentityMalformed;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewerNames;
use Intakt\Core\Review\Contract\RoundProgress;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictStanding;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[ORM\Entity]
#[ORM\Table(name: 'review_round')]
final class ReviewRound implements HasPlace
{
    // The pauses after a verdict that is not published, in minutes: the original publication's, then each retry's; the last one repeats, because a verdict is retried until it is published or its head is superseded.
    private const array RETRY_PAUSES = [5, 15, 45, 60];

    // A count no claim reaches, because a round whose approval a later withdrawal of its head ended has nothing left to publish.
    private const int RETRIES_ENDED = -1;

    // The properties are not readonly because the lazy proxy a reviewer holds for its round sets them again when it loads. The reviewers are ordered by id, the panel order the ids are handed out in, because an engine returns unordered rows as it keeps them, and PostgreSQL moves a row it updates, so repeated rounds listed their reviewers differently.
    /** @var Collection<int, RoundReviewer> */
    #[ORM\OneToMany(targetEntity: RoundReviewer::class, mappedBy: 'round', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private Collection $reviewers;

    #[ORM\Column(length: 16, enumType: RoundState::class)]
    private RoundState $state = RoundState::Collecting;

    // Empty by default, because a round stored before migration Version20261031140000 has no identity.
    #[ORM\Column(name: 'verdict_identity', length: 512, options: ['default' => ''])]
    private string $identity;

    #[ORM\Embedded(class: ReviewSubject::class, columnPrefix: false)]
    private ReviewSubject $subject;

    // Kept with the round when it completes, because the change's ledger moves on with later rounds and skips the verdicts of a round that completes after a newer one; nullable rather than defaulted, because DBAL's MySQL platform leaves a default on a text column out of the column declaration, so a declared default would not reach the MySQL schema.
    #[ORM\Column(name: 'reported_findings', type: 'text', nullable: true)]
    private ?string $reportedFindings = null;

    // Kept with the round when it completes, because its indexing runs later in a worker, when a newer round may have reopened what this one resolved.
    #[ORM\Column(name: 'resolved_findings', type: 'text', nullable: true)]
    private ?string $resolvedFindings = null;

    // Kept apart from the resolved findings, because a round completed before migration Version20261112110000 kept those under its reviewer's ids, and only a null here tells such a round apart.
    #[ORM\Column(name: 'resolved_finding_ids', type: 'text', nullable: true)]
    private ?string $resolvedFindingIds = null;

    #[ORM\Column(name: 'verdicts_stale', options: ['default' => false])]
    private bool $verdictsStale = false;

    // Null on a round marked before migration Version20261215161000, which reads as a failed check because its withdrawal said so then.
    #[ORM\Column(name: 'stale_cause', length: 32, nullable: true, enumType: WithdrawalCause::class)]
    private ?WithdrawalCause $staleCause = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $replay = false;

    #[ORM\Embedded(class: KeptPublication::class, columnPrefix: false)]
    private KeptPublication $publication;

    // Null on a round judged before migration Version20261220110000, which reads as due at once, because nothing armed a retry for it.
    #[ORM\Column(name: 'publication_retry_at', nullable: true)]
    private ?DateTimeImmutable $publicationRetryAt = null;

    #[ORM\Column(name: 'publication_retries', options: ['default' => 0])]
    private int $publicationRetries = 0;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'uuid')]
        private Uuid $id,
        ReviewTarget $target,
        #[ORM\Embedded(class: ChangeRound::class, columnPrefix: false)]
        private ChangeRound $change,
    ) {
        $this->reviewers = new ArrayCollection();
        $this->publication = new KeptPublication();
        $this->subject = $target->subject;
        $this->identity = $target->identity->recorded();
    }

    // A round without an identity cannot show what its verdicts were given on, so every field counts as changed.
    public function standingAt(VerdictIdentity $current, HeadMove $move): VerdictStanding
    {
        if ('' === $this->identity) {
            return VerdictStanding::stale(IdentityField::cases());
        }

        // The head itself was refused after the round started, so no identity, however unchanged, brings its verdicts back.
        if ($this->verdictsStale) {
            return VerdictStanding::stale([IdentityField::Head]);
        }

        return VerdictIdentity::fromRecorded($this->identity)->standingAt($current, $move);
    }

    // The first cause stays once the round is stale, also the failed check a round marked before migration Version20261215161000 reads as, because a withdrawal the forge already shows must not change its reason when a later refusal marks the round again.
    public function markVerdictsStale(WithdrawalCause $cause = WithdrawalCause::FailedCheck): void
    {
        if (!$this->verdictsStale) {
            $this->staleCause = $cause;
        }

        $this->verdictsStale = true;
    }

    public function staleCause(): WithdrawalCause
    {
        return $this->staleCause ?? WithdrawalCause::FailedCheck;
    }

    // Never for a round stored before identities were recorded, because its head is not known.
    public function sharesHeadWith(self $other): bool
    {
        try {
            return $this->identity()->commits->head->hash === $other->identity()->commits->head->hash;
        } catch (RecordedIdentityMalformed) {
            return false;
        }
    }

    // Null for an identity that cannot be read, as sharesHeadWith() reads it as no shared head.
    public function headHash(): ?string
    {
        return VerdictIdentity::headHashOfRecorded($this->identity);
    }

    public function hasStaleVerdicts(): bool
    {
        return $this->verdictsStale;
    }

    public function recordPublication(DateTimeImmutable $at, HeadStatus $status, OwnerFindings $ownerFindings): void
    {
        $this->publication = KeptPublication::taken($at, $status, $ownerFindings);
    }

    // Armed when the round opens and again when it is judged, beside the first publication, so a restart that loses a queue entry of either stage finds the deadline stored.
    public function armPublicationRetry(DateTimeImmutable $now): void
    {
        $this->publicationRetries = 0;
        $this->publicationRetryAt = $this->afterPause($now, 0);
    }

    public function endPublicationRetries(): void
    {
        $this->publicationRetries = self::RETRIES_ENDED;
    }

    // Only for a round published as waiting, because any other one still has its own publication to come, and not once the retries ended, because the last look already showed what the head waits for.
    public function bringPublicationRetryForward(DateTimeImmutable $now): void
    {
        if (HeadStatus::Pending === $this->publishedStatus() && $this->isLookedAtAgain()) {
            $this->publicationRetryAt = $now;
        }
    }

    public function isLookedAtAgain(): bool
    {
        return self::RETRIES_ENDED !== $this->publicationRetries;
    }

    // Due again once the round itself is marked stale, because its own withdrawal is still to be published.
    public function publicationRetryIsDue(DateTimeImmutable $now): bool
    {
        $ended = !$this->isLookedAtAgain() && !$this->verdictsStale;

        return !$ended && (!$this->publicationRetryAt instanceof DateTimeImmutable || $this->publicationRetryAt <= $now);
    }

    // The next deadline is set when the retry is queued, so a worker that dies with it still leaves a later one stored.
    public function claimPublicationRetry(DateTimeImmutable $now): int
    {
        ++$this->publicationRetries;
        $this->publicationRetryAt = $this->afterPause($now, $this->publicationRetries);

        return $this->publicationRetries;
    }

    public function publishedAt(): ?DateTimeImmutable
    {
        return $this->publication->at();
    }

    public function publishedStatus(): ?HeadStatus
    {
        return $this->publication->status();
    }

    public function publishedOwnerFindings(): ?OwnerFindings
    {
        return $this->publication->ownerFindings();
    }

    public function publishedBeforeOwnerFindingsWereKept(): bool
    {
        return $this->publication->predatesOwnerFindings();
    }

    public function recoverOwnerFindings(OwnerFindings $ownerFindings): void
    {
        $this->publication = $this->publication->withOwnerFindings($ownerFindings);
    }

    public function markAsReplay(): void
    {
        $this->replay = true;
    }

    public function replayMark(): ReplayMark
    {
        return $this->replay ? ReplayMark::Replay : ReplayMark::Live;
    }

    // Throws for a round stored before identities were recorded, because such a round names no head to publish on.
    public function identity(): VerdictIdentity
    {
        return VerdictIdentity::fromRecorded($this->identity);
    }

    public function addReviewer(UuidV7 $id, PanelReviewer $member): void
    {
        $this->reviewers->add(new RoundReviewer($id, $this, $member, $this->reviewers->count()));
    }

    public function id(): Uuid
    {
        return $this->id;
    }

    public function project(): string
    {
        return $this->subject->project;
    }

    public function checkoutRoot(): string
    {
        return $this->subject->checkoutRoot;
    }

    public function task(): string
    {
        return $this->subject->task;
    }

    public function diff(): string
    {
        return $this->subject->diff;
    }

    public function change(): string
    {
        return $this->change->change;
    }

    public function number(): int
    {
        return $this->change->number;
    }

    public function openFindingsJson(): ?string
    {
        return $this->change->openFindings;
    }

    public function closedFindingsJson(): ?string
    {
        return $this->change->closedFindings;
    }

    public function reportedFindingsJson(): ?string
    {
        return $this->reportedFindings;
    }

    public function keepReportedFindings(string $json): void
    {
        $this->reportedFindings = $json;
    }

    public function resolvedFindingsJson(): ?string
    {
        return $this->resolvedFindings;
    }

    public function keepResolvedFindings(string $json): void
    {
        $this->resolvedFindings = $json;
    }

    public function resolvedFindingIdsJson(): ?string
    {
        return $this->resolvedFindingIds;
    }

    public function keepResolvedFindingIds(string $json): void
    {
        $this->resolvedFindingIds = $json;
    }

    // In panel order, because PostgreSQL returns the stored rows in storage order, which an update changes.
    /**
     * @return list<RoundReviewer>
     */
    public function reviewers(): array
    {
        $reviewers = array_values($this->reviewers->toArray());
        usort($reviewers, static fn (RoundReviewer $one, RoundReviewer $other): int => $one->panelOrder($other));

        return $reviewers;
    }

    public function everyReviewerFinished(): bool
    {
        return array_all($this->reviewers(), static fn (RoundReviewer $reviewer): bool => $reviewer->isFinished());
    }

    public function endedWithReplacedHead(): bool
    {
        return array_any($this->reviewers(), static fn (RoundReviewer $reviewer): bool => $reviewer->endedWithReplacedHead());
    }

    // A stopped reviewer ends with a verdict, so only the ledger knows it was stopped, and the caller names it.
    /**
     * @param list<string> $stopped
     */
    public function progress(array $stopped = []): RoundProgress
    {
        $finished = [];
        $started = 0;

        foreach ($this->reviewers() as $reviewer) {
            $id = $reviewer->id()->toRfc4122();

            if ($reviewer->hasStarted()) {
                ++$started;
            }

            if ($reviewer->isFinished()) {
                $finished[$id] = in_array($id, $stopped, true) ? FinishedState::Stopped : FinishedState::from($reviewer->state()->value);
            }
        }

        return new RoundProgress(count($finished), count($this->reviewers()), RoundState::Judged === $this->state, $finished, $started, waitingOn: $this->unfinishedReviewers());
    }

    public function state(): RoundState
    {
        return $this->state;
    }

    public function place(): string
    {
        return $this->state->value;
    }

    public function moveTo(string $place): void
    {
        $this->state = RoundState::from($place);
    }

    private function afterPause(DateTimeImmutable $now, int $attempt): DateTimeImmutable
    {
        $minutes = self::RETRY_PAUSES[min($attempt, count(self::RETRY_PAUSES) - 1)];

        return $now->modify(sprintf('+%d minutes', $minutes));
    }

    private function unfinishedReviewers(): ReviewerNames
    {
        $unfinished = array_filter($this->reviewers(), static fn (RoundReviewer $reviewer): bool => !$reviewer->isFinished());

        return new ReviewerNames(...array_map(static fn (RoundReviewer $reviewer): string => $reviewer->roleName(), array_values($unfinished)));
    }
}
