<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\JobVerdict;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Domain\OwnerProposals;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitingVerdict;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Override;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ValidationException;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

// The job's answer is read and checked here like an answer in the app's own process, because the job's CLI, which reads a read-only clone of the exact head and reaches only its vendor, is model output like any other.
final readonly class ReviewerInJob implements JobReviewer
{
    private VerdictInText $text;

    public function __construct(
        private ReviewerPrompt $prompt,
        private JobPrompt $jobPrompt,
        private HeadClones $clones,
        private ReviewJob $jobs,
        private AccountLogins $logins,
        private VerdictParser $parser,
        private ValidatorInterface $validator,
        SerializerInterface $serializer,
        private OpenFindingIds $ids = new OpenFindingIds(),
        private DiffAddedLines $changed = new DiffAddedLines(new DiffPaths()),
    ) {
        // The form the job prompt asks for, because the job's CLI cannot hold its answer to a schema.
        $this->text = new VerdictInText($serializer, AnswerForm::ProseAroundBlock);
    }

    /**
     * @throws ReviewJobFailure
     */
    #[Override]
    public function review(ReviewRequest $request, JobReview $job, ResolvedModel $model): JobVerdict
    {
        $answer = $this->answeredInAJob($request, $job, $model);
        // Only for a job that gave a result, because a review that throws may have asked no account, and a retry kept off that account could wait for good; so a runner that fails after the job started names none either.
        $request->accounts?->sentTo($answer->account);

        return $answer;
    }

    /**
     * @throws ReviewJobFailure
     */
    private function answeredInAJob(ReviewRequest $request, JobReview $job, ResolvedModel $model): JobVerdict
    {
        // The account the call runs on, never another's, because its usage is settled on that account; none for an API-key provider, because the review job refuses it for want of a CLI.
        $login = match ($model->provider) {
            Provider::ClaudeCode => $this->logins->claudeCode($request->accounts?->except),
            Provider::Codex => $this->logins->codex($request->accounts?->except),
            default => null,
        };
        $clone = $this->clones->cloneAt($request->checkout->root(), $job->head);

        // Removed also when the job throws, because a head must not stay on the host.
        try {
            $wholeDiff = $this->wholeDiffFor($request, $model);
            $diffFile = null === $wholeDiff ? null : $this->clones->placeTheDiffIn($clone, $wholeDiff);
            // None in the docs lane, because it may run no probe (docs/design/05-architecture/14-threat-model.md).
            $probes = ReviewLane::Docs === $request->conversation->lane ? null : $job->probes;
            $prompt = $this->promptFor($request, $model, $diffFile);
            $run = new ReviewJobRequest($request->brief->change->project, $clone, $job->head->hash, $job->reviewer, $model, $prompt, $login, $job->seconds, $diffFile, $probes);
            [$run, $answer] = $this->answered($run);
            $read = $this->confirmedRead($clone, $job, $answer);
        } catch (UnreadableJobAnswer $unreadable) {
            // An unreadable verdict, so the vendor settles its usage and tries again in a new job, as for an answer that is no verdict.
            return new JobVerdict($unreadable->asUnreadableVerdict(), false, $unreadable->usage, $login?->account);
        } catch (ReviewJobFailure $failure) {
            // Kept instead of thrown once the CLI ran, because what it reported, also when that is nothing, decides how the call is recorded.
            return ReviewJobStage::BeforeTheCli === $failure->stage ? throw $failure : new JobVerdict($failure, false, $failure->usage, $login?->account);
        } finally {
            $this->removeKeepingTheResult($clone);
        }

        $parsed = $this->answerOrRefusal($run, $answer);
        $verdict = $this->verdictOrRefusal($request, $parsed, $this->readWhole($diffFile, $wholeDiff, $answer));

        return new JobVerdict($verdict instanceof Verdict ? $this->withRecordedEvidence($verdict, $job->probes, $run) : $verdict, $read, $answer->usage, $login?->account, $this->citesTheChange($request, $parsed));
    }

    // The whole diff of the lane, because the prompt cut that one; Claude Code reads its file with its Read tool, Codex through the diff reader the job gives it with the file.
    private function wholeDiffFor(ReviewRequest $request, ResolvedModel $model): ?string
    {
        if (!in_array($model->provider, [Provider::ClaudeCode, Provider::Codex], true) || !$this->prompt->cutsTheDiffOf($request->brief)) {
            return null;
        }

        return $this->prompt->fencedWholeDiffOf($request->brief);
    }

    private function promptFor(ReviewRequest $request, ResolvedModel $model, ?string $diffFile): string
    {
        $reviewer = null === $diffFile ? $this->prompt : $this->prompt->withTheDiffIn($diffFile);
        $job = null === $diffFile ? $this->jobPrompt : $this->jobPrompt->withTheDiffIn($diffFile);
        $job = ReviewLane::Docs === $request->conversation->lane ? $job->withoutProbes() : $job;

        return $job->textOf($reviewer->messagesFor($request->conversation, $request->brief, $request->checkout), $this->formOf($model));
    }

    // Codex reads no file of the checkout in its job, so it answers in the form that cites the lines it judged; Claude Code keeps the plain form, whose proof is its confirmed read.
    /**
     * @return class-string<ReviewerAnswer|CitingVerdict>
     */
    private function formOf(ResolvedModel $model): string
    {
        return Provider::Codex === $model->provider ? CitingVerdict::class : ReviewerAnswer::class;
    }

    // With the run that answered, because the answer is redacted of that run's login. Run once more on an expired access token, because the backend can expire one days before the age rule refreshes it; the job stays the orchestrator's, so its egress never reaches the login's refresh endpoint.
    /**
     * @return array{ReviewJobRequest, ReviewJobAnswer}
     *
     * @throws ReviewJobFailure|UnreadableJobAnswer
     */
    private function answered(ReviewJobRequest $run): array
    {
        try {
            return [$run, $this->jobs->run($run)];
        } catch (CodexTokenExpired $expired) {
            return $this->answeredWithARefreshedLogin($run, $expired);
        }
    }

    // Once only, so a login whose fresh token the backend expires again ends the job as any account error does.
    /**
     * @return array{ReviewJobRequest, ReviewJobAnswer}
     *
     * @throws ReviewJobFailure|UnreadableJobAnswer
     */
    private function answeredWithARefreshedLogin(ReviewJobRequest $run, CodexTokenExpired $expired): array
    {
        $retry = $run->withLogin($this->refreshed($expired));

        try {
            return [$retry, $this->jobs->run($retry)];
        } catch (CodexTokenExpired $again) {
            throw $this->jobs->failureAfterARepeatedExpiry($again);
        }
    }

    // A refused refresh has taken the account out already, so what the expired job reported is thrown with that rejection.
    /**
     * @throws ReviewJobFailure
     */
    private function refreshed(CodexTokenExpired $expired): AccountLogin
    {
        try {
            return $this->logins->codexRefreshed($expired->login);
        } catch (AuthenticationException) {
            throw $this->jobs->failureAfterARefusedRefresh($expired);
        }
    }

    // Caught here, because a check that fails confirms no read and the job's usage still has to settle the call.
    private function confirmedRead(string $clone, JobReview $job, ReviewJobAnswer $answer): bool
    {
        try {
            return $this->clones->holdsARegularFileOf($clone, $job->head, $answer->readFiles);
        } catch (ExceptionInterface|RepositoryAttributesRefused) {
            return false;
        }
    }

    // Caught, because an exception thrown in finally would replace the job's result and the usage its CLI reported would never settle the call; a clone left behind waits for the planned sweep of old head-* clones.
    private function removeKeepingTheResult(string $clone): void
    {
        try {
            $this->clones->remove($clone);
        } catch (IOException) {
        }
    }

    private function answerOrRefusal(ReviewJobRequest $run, ReviewJobAnswer $answer): ReviewerAnswer|CitingVerdict|VerdictUnreadable
    {
        try {
            return $this->parser->parseWith(fn (): ReviewerAnswer|CitingVerdict => $this->validated($this->answerIn($run, $answer)));
        } catch (VerdictUnreadable $unreadable) {
            return $unreadable;
        }
    }

    // From the CLI's own record of one whole, uncut read of the file Intakt named, because the model's text could claim any read: Claude Code's Read result names the file, and the diff reader's result for Codex, which takes no path, must be the file's exact text. With no file named there is no read.
    private function readWhole(?string $diffFile, ?string $wholeDiff, ReviewJobAnswer $answer): ?string
    {
        if (null === $diffFile || null === $wholeDiff) {
            return null;
        }

        return in_array($diffFile, $answer->completelyReadFiles, true) || $answer->showsAWholeDiffRead($wholeDiff) ? $diffFile : null;
    }

    private function verdictOrRefusal(ReviewRequest $request, ReviewerAnswer|CitingVerdict|VerdictUnreadable $answer, ?string $diffReadWhole): Verdict|VerdictUnreadable
    {
        if ($answer instanceof VerdictUnreadable) {
            return $answer;
        }

        $plain = $answer instanceof CitingVerdict ? $answer->withoutCitations() : $answer;

        try {
            return $this->checked($request, $plain->toVerdict(), $diffReadWhole);
        } catch (VerdictUnreadable $unreadable) {
            return $unreadable;
        }
    }

    // Evidence is replaced by the run Intakt recorded for this review, or dropped, because the model could claim any output.
    private function withRecordedEvidence(Verdict $verdict, JobProbes $probes, ReviewJobRequest $run): Verdict
    {
        return $verdict->withFindings(array_map(static fn (Finding $finding): Finding => $finding->evidence instanceof Evidence ? $finding->withEvidence($probes->shownBy($finding->evidence->probe)?->asEvidence($run->withoutLogin(...))) : $finding, $verdict->findings));
    }

    // Checked against the diff the job's prompt carried, because the model could echo another, and only from the answer's typed places, because its prose decides nothing; a removed line counts at its old place, because a change that only deletes has no added line to cite. The two sides stay apart, because one number names different lines in the old and the changed file.
    private function citesTheChange(ReviewRequest $request, ReviewerAnswer|CitingVerdict|VerdictUnreadable $answer): bool
    {
        $diff = $request->brief->change->diff;

        return $answer instanceof CitingVerdict && $answer->citesALineOf($this->changed->in($diff), $this->changed->removedIn($diff));
    }

    private function answerIn(ReviewJobRequest $run, ReviewJobAnswer $answer): ReviewerAnswer|CitingVerdict
    {
        return CitingVerdict::class === $this->formOf($run->model)
            ? $this->text->citingVerdictOf($answer->text, $run->withoutLogin(...))
            : $this->text->verdictOf($answer->text, $run->withoutLogin(...));
    }

    // Checked here, because no platform's validator sees an answer read from a job.
    /**
     * @template T of ReviewerAnswer|CitingVerdict
     *
     * @param T $verdict
     *
     * @return T
     */
    private function validated(ReviewerAnswer|CitingVerdict $verdict): ReviewerAnswer|CitingVerdict
    {
        $violations = $this->validator->validate($verdict);

        return 0 === count($violations) ? $verdict : throw new ValidationException($violations);
    }

    /**
     * @throws VerdictUnreadable
     */
    private function checked(ReviewRequest $request, Verdict $verdict, ?string $diffReadWhole): Verdict
    {
        $this->ids->refuseClaimedFailureIds($verdict);
        $counted = $this->ids->asTheRoundCounts($request->brief, $this->proposalsLowered($request, $verdict));

        // Refused in plain code, as in the app's own process, because the note that a text was cut is only prompt text.
        $cut = $this->stillCut($request, $diffReadWhole);
        if ($counted->mayCountAsApproval() && $cut) {
            return $counted->refusedAsCut();
        }

        $checked = $this->ids->checkedAgainst($request->brief, $counted);

        return $checked->needsReadProof() && $cut ? $checked->withInputCut() : $checked;
    }

    // Before the cut check and the vendor's read check, as ReviewerAgent does, because a proposal lowered to a P3 can count as approval.
    private function proposalsLowered(ReviewRequest $request, Verdict $verdict): Verdict
    {
        return ReviewLane::Docs === $request->conversation->lane ? new OwnerProposals()->applyToVerdict($verdict) : $verdict;
    }

    // A cut task is never made whole, and a cut diff only by the proof of its file's whole read, so the exception leaves no other text out of the refusal.
    private function stillCut(ReviewRequest $request, ?string $diffReadWhole): bool
    {
        return $this->prompt->cutsTheTaskOf($request->brief) || ($this->prompt->cutsTheDiffOf($request->brief) && null === $diffReadWhole);
    }
}
