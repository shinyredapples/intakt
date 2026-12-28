<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\Domain\SessionUsage;

// Untrusted, because the builder wrote both: the hand-back check reads the bundle before anything trusts it.
final readonly class BuildJobOutcome
{
    // Fixed words without the account or its reset, because the failure is printed and shown on the task's page.
    public const string AT_A_LIMIT = 'the build stopped at a usage limit of the account it ran on';

    public function __construct(
        public BuildVerdict $verdict,
        public ?string $bundle = null,
        public ?string $pullRequestText = null,
        public string $log = '',
        public ?BuildQuestion $question = null,
        // Beside the verdict, because a stopped session still bundles what it committed and its hand-back goes through the same check as any cut session's.
        public ?BuildStopCause $stopCause = null,
        // Null only when the runner refused the output, because then no log was read.
        public ?SessionUsage $usage = null,
        // Null when the runner refused the output, because nothing of it can be read then.
        public ?BuildObservation $observation = null,
        // Null when the job handed back no context.log (an older script, a killed job, a refused output), so such a row reads as no figures and not as malformed ones.
        public ?ContextFigures $context = null,
        // Only in a built outcome, because only a job that bundled a smaller change leaves work out for size; untrusted until the head passes the checks.
        public ?BuildRemainder $remainder = null,
        // The login the job signed in with, because a new pick could name another account and the checks would look for the wrong value.
        public ?AccountLogin $login = null,
        // Whatever the verdict, because the account stands at its limit also when the job had finished its work before.
        public ?AccountLimit $limit = null,
        // The head the run itself put on the branch when a limit stopped a session, because the later checks and a parked question belong to it and not to the head the run started from.
        public ?string $pushedHead = null,
        // Why the work of a session stopped at a limit could not go to another account, because the limit alone would not say that its commits were refused.
        public ?string $notHandedOn = null,
    ) {
    }

    public function built(): bool
    {
        return BuildVerdict::Built === $this->verdict;
    }

    public function failure(): ?string
    {
        return match (true) {
            $this->built() => null,
            // The second also for a next session with a stop cause of its own, because the run still stands where the limit stopped it.
            $this->stoppedAtALimit(), null !== $this->notHandedOn => self::AT_A_LIMIT.(null === $this->notHandedOn ? '' : ', and its work could not be handed on: '.$this->notHandedOn),
            default => $this->verdict->reason(),
        };
    }

    // Only a job that wrote no pull request text and that nothing else stopped, because the text says the builder had finished, and a build stopped at its own limits did not end for its account's.
    public function stoppedAtALimit(): bool
    {
        return $this->limit instanceof AccountLimit
            && !$this->stopCause instanceof BuildStopCause
            && null === $this->pullRequestText
            && in_array($this->verdict, [BuildVerdict::NoCommits, BuildVerdict::NoPullRequestText], true);
    }

    public function canBeHandedOn(): bool
    {
        return $this->stoppedAtALimit() && null === $this->notHandedOn;
    }

    // Only a job that ended on its own without a commit, because a stopped, killed or refused job says nothing about what the head needs.
    public function holdIn(Rework $rework): ?HoldReason
    {
        if (BuildVerdict::NoCommits !== $this->verdict || $this->stopCause instanceof BuildStopCause) {
            return null;
        }

        return HoldReason::ofUnchangedRework($rework, $this->pullRequestText);
    }

    public function stoppedFor(?BuildStopCause $cause): self
    {
        return clone($this, ['stopCause' => $cause]);
    }

    public function withRemainder(BuildRemainder $remainder): self
    {
        return clone($this, ['remainder' => $remainder]);
    }

    public function withUsage(SessionUsage $usage): self
    {
        return clone($this, ['usage' => $usage]);
    }

    // With what the sessions before it spent, because one row stands for all of them; null stays null, because nothing says then what this session spent.
    public function includingUsage(?SessionUsage $earlier): self
    {
        return $earlier instanceof SessionUsage ? clone($this, ['usage' => $this->usage?->plus($earlier)]) : $this;
    }

    public function withContext(?ContextFigures $context): self
    {
        return clone($this, ['context' => $context]);
    }

    public function limitedBy(?AccountLimit $limit): self
    {
        return clone($this, ['limit' => $limit]);
    }

    public function observedAs(BuildObservation $observation): self
    {
        return clone($this, ['observation' => $observation]);
    }

    public function pushedAt(string $head): self
    {
        return clone($this, ['pushedHead' => $head]);
    }

    public function notHandedOn(string $reason): self
    {
        return clone($this, ['notHandedOn' => $reason]);
    }

    public function of(BuildJob $job): self
    {
        return clone($this, ['login' => $job->login, 'pushedHead' => $job->pushedHead]);
    }
}
