<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\ReviewerForLoop\Contract\ProjectMode;

// The latest event of a reviewer decides its row, because a reviewer started again after a stopped worker runs anew.
final readonly class ReviewerOutcome
{
    public ReviewerProgress $progress;
    public ?Decision $decision;
    public ?int $findings;
    public ?string $note;
    public ?string $substitute;
    public ?ApprovalProof $proof;
    public ProjectMode $mode;
    public int $interruptions;

    // False until a start is recorded, because a reviewer whose message failed for good is blocked without ever starting.
    public bool $started;

    public function __construct(
        public string $id,
        public string $role,
        public string $tier,
        public DateTimeImmutable $since,
        public ?string $model = null,
    ) {
        $this->progress = ReviewerProgress::Running;
        $this->decision = null;
        $this->findings = null;
        $this->note = null;
        $this->substitute = null;
        $this->proof = null;
        $this->mode = ProjectMode::Live;
        $this->interruptions = 0;
        $this->started = false;
    }

    // The model comes from the latest start alone, because a reviewer started again may run on another model, and a start written before the model was recorded has none.
    public function restarted(DateTimeImmutable $at, ?string $model): self
    {
        return clone (new self($this->id, $this->role, $this->tier, $at, $model), ['started' => true]);
    }

    // The tier stands in for a start written before Intakt recorded the model, so every place that names a reviewer says the same.
    public function modelInWords(): string
    {
        return null === $this->model || '' === $this->model ? $this->tier.' tier, model not recorded' : $this->model;
    }

    // Apart from modelInWords(), because the review page names the model and its AI lab for a reader new to the ids while the CLI, MCP and docs keep the raw id (#3183).
    public function modelAndLab(): string
    {
        if (null === $this->model || '' === $this->model) {
            return $this->modelInWords();
        }

        $lab = AiLab::of($this->model);
        $name = AiLab::modelName($this->model);

        // The id alone also for a bare lab namespace ("anthropic/"), because it names no model to put before the lab.
        return $lab instanceof AiLab && '' !== $name ? $name.' ('.$lab->value.')' : $this->model;
    }

    // A face names what is known, so an older start shows its tier and modelInWords() keeps "model not recorded" (#4490).
    public function faceLabel(): string
    {
        if (null === $this->model || '' === $this->model) {
            return ucfirst($this->tier).' tier';
        }

        return AiLab::of($this->model)->value ?? $this->model;
    }

    // Only a face showing its tier needs a detail, so a face on a recorded model stays as it was (#4490).
    public function faceDetail(): ?string
    {
        return null === $this->model || '' === $this->model ? $this->modelInWords() : null;
    }

    // A reviewer without an outcome is still at work or was stopped, so its face says which in words rather than the ledger's state.
    public function verdictInWords(): string
    {
        return $this->outcome()?->plainWords() ?? (ReviewerProgress::Stopped === $this->progressOf($this) ? 'Stopped' : 'No verdict yet');
    }

    public function outcome(): ?ReviewOutcome
    {
        return ReviewOutcome::ofReviewer($this);
    }

    public function answered(Decision $decision, int $findings, ProjectMode $mode): self
    {
        return clone ($this, ['progress' => ReviewerProgress::Answered, 'decision' => $decision, 'findings' => $findings, 'mode' => $mode]);
    }

    // An answer's own reason, so a blocked verdict Intakt gave is named like a reviewer blocked before it answered.
    public function because(?string $reason): self
    {
        return clone ($this, ['note' => $reason]);
    }

    // Null for an answer recorded without one (no check counted it, or it was written before proofs were recorded), so such a row shows no proof.
    public function provedBy(?ApprovalProof $proof): self
    {
        return clone ($this, ['proof' => $proof]);
    }

    // Only for the answer it came with, so a reviewer that failed or was stopped after an answer shows no proof of it.
    public function proofInWords(): ?string
    {
        return ReviewerProgress::Answered === $this->progressOf($this) ? $this->proofOf($this)?->inWords() : null;
    }

    public function failed(string $failure): self
    {
        return clone ($this, ['progress' => ReviewerProgress::Failed, 'note' => $failure]);
    }

    public function blocked(string $reason): self
    {
        return clone ($this, ['progress' => ReviewerProgress::Blocked, 'note' => $reason]);
    }

    // The count is shown and nothing more, because an outage is a wait that no limit counts.
    public function interrupted(int $interruptions): self
    {
        return clone ($this, ['progress' => ReviewerProgress::Interrupted, 'interruptions' => $interruptions]);
    }

    public function stopped(): self
    {
        return clone ($this, ['progress' => ReviewerProgress::Stopped]);
    }

    // The substitute's model replaces the start's, so the model and the substitute always name the same provider; a catch-up recorded without one keeps the start's model.
    public function substitutedBy(string $provider, ?string $model): self
    {
        return clone ($this, ['substitute' => $provider, 'model' => $model ?? $this->model]);
    }

    // Read through a reviewer rather than `$this`, because PHPStan keeps the constructor's Running for `$this->progress` although `stopped()` sets it (upstream/phpstan-clone-with-readonly-constructor-type).
    private function progressOf(self $reviewer): ReviewerProgress
    {
        return $reviewer->progress;
    }

    // Through a reviewer for the same reason as progressOf(): PHPStan keeps the constructor's null for `$this->proof` although provedBy() sets it.
    private function proofOf(self $reviewer): ?ApprovalProof
    {
        return $reviewer->proof;
    }
}
