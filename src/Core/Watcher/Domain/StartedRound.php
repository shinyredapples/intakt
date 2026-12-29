<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Plugin\Forge\Contract\OpenChange;

// The key is the head, so a second round for the same head cannot be stored, whichever worker tries it.
#[ORM\Entity]
#[ORM\Table(name: 'watcher_started_round')]
final class StartedRound
{
    #[ORM\Id]
    #[ORM\Column(name: 'change_ref', length: 255)]
    private readonly string $change;

    #[ORM\Id]
    #[ORM\Column(length: 64)]
    private readonly string $head;

    #[ORM\Column(options: ['default' => false])]
    private bool $stale = false;

    // Kept on the round, because the round commits before its ledger line is appended, so the line stays owed until the ledger takes it.
    #[ORM\Column(name: 'queued_recorded', options: ['default' => false])]
    private bool $queuedRecorded = false;

    // Kept on the round, because only Review withdraws an approval already on the forge, and a head's next boot must not forget a withdrawal Review did not take.
    #[ORM\Column(name: 'withdrawal_owed', options: ['default' => false])]
    private bool $withdrawalOwed = false;

    // Apart from the stale flag, because a move may have found the round stale before its head returned and failed to boot, and that approval is still on the forge.
    #[ORM\Column(name: 'withdrawal_requested', options: ['default' => false])]
    private bool $withdrawalRequested = false;

    // Kept with the owed withdrawal, because a retry on a later tick no longer has the decision that refused the head; a failed check by default, because every withdrawal owed before migration Version20261215161000 was owed for one.
    #[ORM\Column(name: 'withdrawal_cause', length: 32, enumType: WithdrawalCause::class, options: ['default' => 'failed_check'])]
    private WithdrawalCause $withdrawalCause = WithdrawalCause::FailedCheck;

    // Apart from the stale flag, because a verdict, a close or a hand-over ends a round whose head stays current; written only by ReviewSlots, in the transaction that records the end, so the round holds its review slot until that end commits.
    #[ORM\Column(name: 'round_ended', options: ['default' => false])]
    public private(set) bool $ended = false;

    // Kept on the round, because the retry command only asks, and the watcher's next start of the head decides under the change's held publications whether the fresh round may replace this one.
    #[ORM\Column(name: 'retry_requested', options: ['default' => false])]
    private bool $retryRequested = false;

    // Kept on the round, because its verdicts are judged by the labels it started with; null on a round the release before this column stored, which started with none.
    /** @var ?list<string> */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private readonly ?array $labels;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private readonly string $project,
        OpenChange $started,
        #[ORM\Column(name: 'round_id', length: 36)]
        private readonly string $roundId,
        Labels $labels = new Labels(),
    ) {
        $this->change = $started->id->value;
        $this->head = $started->head->hash;
        $kept = [...$labels];
        // Null for none, as on the rounds the release before this column stores, so both read alike.
        $this->labels = [] === $kept ? null : $kept;
    }

    public function project(): string
    {
        return $this->project;
    }

    public function change(): string
    {
        return $this->change;
    }

    public function head(): string
    {
        return $this->head;
    }

    public function roundId(): string
    {
        return $this->roundId;
    }

    public function labels(): Labels
    {
        return new Labels(...$this->labels ?? []);
    }

    public function isStale(): bool
    {
        return $this->stale;
    }

    public function retryWasRequested(): bool
    {
        return $this->retryRequested;
    }

    // Only once its queued line is recorded, so the fresh round never takes the place of a line still owed.
    public function isReplaceable(): bool
    {
        return $this->needsReplacement() && $this->queuedRecorded;
    }

    public function awaitsReplacement(): bool
    {
        return $this->needsReplacement() && !$this->queuedRecorded;
    }

    // Also on a stale round, because the retry takes it as over too; no approval of this round stands meanwhile, because a retry is refused while a published verdict does.
    public function waitsToBeRetried(): bool
    {
        return $this->retryRequested && $this->needsReplacement();
    }

    public function owesQueuedLine(): bool
    {
        return !$this->queuedRecorded;
    }

    public function owesWithdrawal(): bool
    {
        return $this->withdrawalOwed;
    }

    public function withdrawalWasRequested(): bool
    {
        return $this->withdrawalRequested;
    }

    public function withdrawalCause(): WithdrawalCause
    {
        return $this->withdrawalCause;
    }

    // A round asked to retry counts only once it has ended, because a running round still holds its review slot and may still publish.
    private function needsReplacement(): bool
    {
        return $this->stale || ($this->retryRequested && $this->ended);
    }
}
