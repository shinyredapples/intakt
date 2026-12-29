<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\Contract\Rework;
use Intakt\Core\Build\Domain\BuildModelChange;
use Intakt\Core\Build\Domain\BuildObservation;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\HoldReason;
use Intakt\Core\Build\Domain\SessionModel;
use Intakt\Core\Build\Domain\SessionUsage;
use Intakt\Core\Job\Contract\JobResult;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Untrusted, because the builder wrote both: the hand-back check reads the bundle before anything trusts it.
#[Exclude]
final readonly class BuildJobOutcome
{
    // Fixed words without the account or its reset, because the failure is printed and shown on the task's page.
    public const string AT_A_LIMIT = 'the build stopped at a usage limit of the account it ran on';

    public const string AT_A_REJECTED_LOGIN = 'the vendor rejected the login the build ran on';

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
        // The head the run itself put on the branch when a limit or a rejected login stopped a session, because the later checks and a parked question belong to it and not to the head the run started from.
        public ?string $pushedHead = null,
        // Why the work of a stopped session could not go to the next one, because the limit or the rejection alone would not say that its commits were refused.
        public ?string $notHandedOn = null,
        // The login gateway's word and never the job's, because the job could print a rejection itself.
        public bool $loginRejected = false,
        // Beside the pushed head, because that alone would not say whether a limit or a rejected login made the run push before its end.
        public bool $ranOnAFreshLogin = false,
        // Beside the pushed head, because that one stays an earlier session's, and a push can land although its step failed.
        public bool $pushUnconfirmed = false,
        // The head that push tried to put on the branch, because it may be there; null when the push never got that far.
        public ?string $unconfirmedHead = null,
        // Null only outside RunBuildJob, because only it knows which model it started a job with.
        public ?SessionModel $model = null,
        // Every change of vendor in this run so far, because the run records one row for all its sessions.
        /** @var list<BuildModelChange> */
        public array $modelChanges = [],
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
            $this->stoppedAtALimit(), $this->limit instanceof AccountLimit && null !== $this->notHandedOn => self::AT_A_LIMIT.$this->whyNotHandedOn(),
            null !== $this->notHandedOn => self::AT_A_REJECTED_LOGIN.$this->whyNotHandedOn(),
            // Whatever ended the second session, because its verdict alone would hide the work the first one pushed.
            $this->ranOnAFreshLogin && null !== $this->pushedHead => self::AT_A_REJECTED_LOGIN.' and its commits are pushed, then the session with the refreshed login ended with: '.$this->verdict->reason(),
            // The limit first, because without a refreshed login only a limit makes a run push before its end, and the last session's verdict alone would hide that work.
            $this->loginRejected && null !== $this->pushedHead => self::AT_A_LIMIT.' and pushed its commits, then the vendor rejected the login of the next account, whose session ended with: '.$this->verdict->reason(),
            default => $this->verdict->reason(),
        };
    }

    public function stoppedAtALimit(): bool
    {
        return $this->limit instanceof AccountLimit && $this->endedUnfinished();
    }

    // Only a job that wrote no pull request text and that nothing else stopped, because the text says the builder had finished, and a build stopped at its own limits did not end for its account's.
    public function endedUnfinished(): bool
    {
        return !$this->stopCause instanceof BuildStopCause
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

    public function ranOn(SessionModel $model): self
    {
        return clone($this, ['model' => $model]);
    }

    // With the changes before this session, because one row stands for all of them.
    public function following(self $earlier): self
    {
        return clone($this, ['modelChanges' => $earlier->changingTo($this->model)->modelChanges]);
    }

    // Only another vendor, because the sessions of one vendor in a run all use the same tier's model.
    public function changingTo(?SessionModel $next): self
    {
        if (!$this->model instanceof SessionModel || !$next instanceof SessionModel || $this->model->provider === $next->provider) {
            return $this;
        }

        return clone($this, ['modelChanges' => [...$this->modelChanges, new BuildModelChange($this->model, $next)]]);
    }

    public function withContext(?ContextFigures $context): self
    {
        return clone($this, ['context' => $context]);
    }

    public function limitedBy(?AccountLimit $limit): self
    {
        return clone($this, ['limit' => $limit]);
    }

    public function withTheLoginAnswerOf(JobResult $result): self
    {
        return clone($this, ['loginRejected' => $result->loginRejected]);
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

    public function onAFreshLogin(): self
    {
        return clone($this, ['ranOnAFreshLogin' => true]);
    }

    public function withoutAConfirmedPush(string $reason, ?string $attemptedHead = null): self
    {
        return clone($this, ['notHandedOn' => $reason, 'pushUnconfirmed' => true, 'unconfirmedHead' => $attemptedHead]);
    }

    public function of(BuildJob $job): self
    {
        return clone($this, ['login' => $job->login, 'pushedHead' => $job->pushedHead]);
    }

    private function whyNotHandedOn(): string
    {
        return null === $this->notHandedOn ? '' : ', and its work could not be handed on: '.$this->notHandedOn;
    }
}
