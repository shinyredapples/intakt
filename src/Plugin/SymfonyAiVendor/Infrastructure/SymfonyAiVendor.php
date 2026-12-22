<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Exception\RetryableException;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewServerReads;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierNotMapped;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangesWithoutFindings;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobVerdict;
use Intakt\Core\Review\Contract\NoReviewServerAccess;
use Intakt\Core\Review\Contract\ReviewCeiling;
use Intakt\Core\Review\Contract\Reviewer;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Contract\StreamCutBy;
use Intakt\Core\Review\Contract\StreamEndedEarly;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStep;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Plugin\Vendor\Contract\LockedBeforeTheCall;
use Intakt\Plugin\Vendor\Contract\ProviderUnreachable;
use Intakt\Plugin\Vendor\Contract\UsageNotRecorded;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use Symfony\AI\Platform\Exception\IncompleteStreamException;
use Symfony\AI\Platform\Exception\MaxOutputTokensException;
use Symfony\AI\Platform\Exception\RetryableExceptionInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Throwable;

// Public because no service injects it before the panel (plan T8), and an unused private service is removed.
#[Autoconfigure(public: true)]
final readonly class SymfonyAiVendor implements Vendor
{
    private const int RETRY_ROOM = 2;

    // Kept free beside a job's own limit, because cloning the head and the work before and after the job take time too.
    private const int JOB_SETUP_SECONDS = 300;

    public function __construct(
        private TierInvoker $tiers,
        private TierResolver $resolver,
        private Reviewer $reviewer,
        private VerdictStep $verdictStep,
        private UsageLedger $usage,
        private VendorAccountLimit $accounts,
        private ClockInterface $clock,
        private ReviewServerAccesses $servers,
    ) {
    }

    /**
     * @throws LockedBeforeTheCall
     * @throws VendorAccountBusy
     */
    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $started = $this->clock->now();

        try {
            $answering = $this->answering($project, $tier);
            $configured = $this->resolver->configured($project, $tier);
        } catch (RetryableException $lock) {
            throw new LockedBeforeTheCall($lock);
        }

        $reserved = fn (ResolvedModel $model, ReviewRequest $asked): UsageReservation => $this->reservedFor($project, new AnsweringTier($tier, $model), $asked->conversation);
        $attempt = fn (ResolvedModel $model, ReviewRequest $asked): Verdict => $this->verdictOn($model, $reserved($model, $asked), $asked);
        $unstreamed = fn (ReviewRequest $asked): Verdict => $this->unstreamedVerdictOn($answering, $reserved($answering, $asked), $asked);
        $first = fn (): Verdict => $attempt($answering, $this->inTimeLeft($answering, $request, $this->jobSecondsLeft($started)));
        // Checked before the reservation, so none is made when only the margin is left, and read again after it, because the reservation takes time too: that reading is the job's limit, and at 0 or less the unused reservation is settled with no usage and the first failure stands.
        $retry = function (MaxOutputTokensException|VerdictUnreadable|ChangesWithoutFindings|ApprovalWithoutRead|ProviderUnreachable|IncompleteStreamException $failure) use ($answering, $tier, $request, $started, $reserved, $unstreamed): Verdict {
            $this->jobTimeLeft($answering, $request, $started) ?? throw $failure;
            $timed = function (ResolvedModel $model, ReviewRequest $asked) use ($answering, $started, $reserved, $failure): Verdict {
                $reservation = $reserved($model, $asked);

                return $this->verdictOn($model, $reservation, $this->inTimeLeft($answering, $asked, $this->jobTimeLeft($answering, $asked, $started) ?? $this->unusedAfter($reservation, $failure)));
            };

            return match (true) {
                $failure instanceof MaxOutputTokensException, $failure instanceof VerdictUnreadable => $timed($this->withMoreRoom($answering, $tier), $this->inNewConversation($request)),
                $failure instanceof ChangesWithoutFindings => $timed($answering, $this->inConversation($request, $this->askedAgain($request)->toldToNameFindings())),
                $failure instanceof ApprovalWithoutRead => $timed($answering, $this->inConversation($request, $failure->toldWhy($this->askedAgain($request)))),
                $failure instanceof ProviderUnreachable => $timed($answering, $this->inNewConversation($request)),
                $answering->provider->streams() && !$failure->getPrevious() instanceof RetryableExceptionInterface => $this->unstreamedAfter($failure, fn (): Verdict => $unstreamed($this->inNewConversation($request))),
                default => throw $failure,
            };
        };

        // Around the whole review on the provider that answers it, so a substitute keeps its own limit and a review refused for a busy account reserves and counts no usage.
        return $this->accounts->run($answering->provider, fn (): VendorReview => $this->reviewedBy($answering, $configured, fn (): Verdict => $this->retriedOnce($first, $retry)));
    }

    /**
     * @throws VendorAccountBusy
     */
    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        $answering = $this->answering($project, self::VERDICT_STEP_TIER);

        return $this->accounts->run($answering->provider, fn (): VerdictStepCall => $this->judgementOn($answering, $this->usage->reserve($project, new AnsweringTier(self::VERDICT_STEP_TIER, $answering), $request->round), $request));
    }

    // Read from the mapping that throws TierNotMapped on a call, so the answer and the call never disagree; it covers only the mapping, not whether a provider is available, so a tier whose provider is disabled still counts even when no substitute answers for it.
    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        try {
            $this->resolver->configured($project, $tier);
        } catch (TierNotMapped) {
            return false;
        }

        return true;
    }

    private function answering(string $project, Tier $tier): ResolvedModel
    {
        try {
            return $this->tiers->answering($project, $tier);
        } catch (EveryAccountCoolingDown|EveryProviderOut|EveryKeyRejected $out) {
            throw $this->typed($out);
        }
    }

    private function reservedFor(string $project, AnsweringTier $tier, ReviewerConversation $conversation): UsageReservation
    {
        try {
            return $this->usage->reserveForReviewer($project, $tier, $conversation);
        } catch (UsageNotRecorded $refused) {
            throw $this->beforeTheCall($refused);
        }
    }

    // A lock on the usage ledger is a lock before the call like any other; only for a row no model was asked before.
    private function beforeTheCall(UsageNotRecorded $refused): LockedBeforeTheCall|UsageNotRecorded
    {
        return $refused->wasLockedOut() ? new LockedBeforeTheCall($refused) : $refused;
    }

    private function verdictOn(ResolvedModel $answering, UsageReservation $reservation, ReviewRequest $request): Verdict
    {
        // Checked after the usage is settled, so retriedOnce() asks once more and the call's tokens still count.
        return ApprovalWithoutRead::askedAgainIfFirst($this->answerOn($answering, $reservation, $request), $answering, $request);
    }

    private function answerOn(ResolvedModel $answering, UsageReservation $reservation, ReviewRequest $request): Verdict
    {
        $job = $request->job;
        if ($job instanceof JobReview && JobRoute::takes($answering, $request)) {
            return $this->jobVerdictOn($answering, $reservation, fn (): JobVerdict => $job->answerTo($request, $answering));
        }

        try {
            $options = [...$this->serverOptions($answering, $request), ...$this->sessionOptions($answering, $request)];
        } catch (NoReviewServerAccess) {
            // Settled with no usage, because the CLI never started; blocked like an API-key reviewer whose toolbox cannot reach the server.
            $this->settleUnasked($reservation);

            return Verdict::noTools();
        } catch (RetryableException $lock) {
            throw $this->lockedBeforeTheCall($reservation, $lock);
        }

        return $this->verdictThrough(new TierRoutedPlatform($this->tiers, $answering, $options), $reservation, $request);
    }

    private function settleUnasked(UsageReservation $reservation): void
    {
        try {
            $this->usage->settle($reservation);
        } catch (UsageNotRecorded $refused) {
            throw $this->beforeTheCall($refused);
        }
    }

    // Settled with no usage, because no model was asked; a lock on that row too must not hide this one, and the ledger has logged the row.
    private function lockedBeforeTheCall(UsageReservation $reservation, RetryableException $lock): LockedBeforeTheCall
    {
        try {
            $this->usage->settle($reservation);
        } catch (UsageNotRecorded) {
            // Ignored, because the review starts again either way and the new try reserves its own row.
        }

        return new LockedBeforeTheCall($lock);
    }

    // Without server options, because only a subscription CLI is given them and its calls never stream, so they are never retried unstreamed.
    private function unstreamedVerdictOn(ResolvedModel $answering, UsageReservation $reservation, ReviewRequest $request): Verdict
    {
        return $this->verdictThrough(new TierRoutedPlatform($this->tiers, $answering, catalog: new UnstreamedModelCatalog()), $reservation, $request);
    }

    // What is left of the reviewer's hold less the setup margin; no new job starts at 0 or less, because it would have no time of its own.
    private function jobSecondsLeft(DateTimeImmutable $started): int
    {
        return ReviewCeiling::SECONDS - ($this->clock->now()->getTimestamp() - $started->getTimestamp()) - self::JOB_SETUP_SECONDS;
    }

    // A job gets at most the time left in the reviewer's hold less the setup margin, because a verdict after the hold is discarded as late; the time is counted from the vendor's call, as the reviewer's hold starts just before it.
    private function inTimeLeft(ResolvedModel $answering, ReviewRequest $request, int $seconds): ReviewRequest
    {
        $job = $request->job;
        if (!$job instanceof JobReview || !JobRoute::takes($answering, $request)) {
            return $request;
        }

        return new ReviewRequest($request->checkout, $request->brief, $request->conversation, $request->agentSession, $job->within($seconds));
    }

    // Null when a job would have no time of its own; a review outside a job is never short of time here.
    private function jobTimeLeft(ResolvedModel $answering, ReviewRequest $request, DateTimeImmutable $started): ?int
    {
        $left = $this->jobSecondsLeft($started);

        return JobRoute::takes($answering, $request) && $left <= 0 ? null : $left;
    }

    // Settled with no usage, because no job started for the reservation; the failure before it stands.
    private function unusedAfter(UsageReservation $reservation, Throwable $failure): never
    {
        $this->usage->settle($reservation);

        throw $failure;
    }

    // Twice the tier's default when the mapping sent none, because the model's own default stopped the call then.
    private function withMoreRoom(ResolvedModel $answering, Tier $tier): ResolvedModel
    {
        return $answering->withMaxOutput(self::RETRY_ROOM * ($answering->maxOutput ?? $tier->defaultMaxOutput()));
    }

    private function inNewConversation(ReviewRequest $request): ReviewRequest
    {
        return $this->inConversation($request, $this->askedAgain($request));
    }

    // A new conversation, because the stopped one is stored under its id and the store refuses a second start under it.
    private function askedAgain(ReviewRequest $request): ReviewerConversation
    {
        return $request->conversation->askedAgainAs(new UuidV7(UuidV7::generate($this->clock->now())));
    }

    private function inConversation(ReviewRequest $request, ReviewerConversation $conversation): ReviewRequest
    {
        return new ReviewRequest($request->checkout, $request->brief, $conversation, $request->agentSession?->anew(), $request->job);
    }

    // A second cut keeps the first cut's reason, so the reviewer ends as it did before the retry; a provider failure of the retry follows its own rule, so an outage is handled as one, and no other failure of it is retried, because retriedOnce() catches only the first try's.
    /**
     * @param Closure(): Verdict $unstreamed
     */
    private function unstreamedAfter(IncompleteStreamException $cut, Closure $unstreamed): Verdict
    {
        try {
            return $unstreamed();
        } catch (IncompleteStreamException) {
            throw $cut;
        }
    }

    // Retried once, because a call stopped by the output limit or an answer that is no verdict leaves nothing to judge and the same room could stop it again, a changes verdict without findings is no verdict either, a Claude Code approval refused as unread may only have skipped a read its CLI can make and a Codex job's refused as uncited only a citation its answer form asks for, an endpoint that could not be reached is often reached on the next call, and a stream cut before its answer completed may be a streaming fault the provider does not have unstreamed; a second failure fails the reviewer. A stream that a subscription CLI cut is not retried, because its call never streamed, and neither is a cut caused by a provider outage, because the outage has already cooled the account down and retrying would turn a blocked reviewer into a waiting one.
    /**
     * @param Closure(): Verdict                                                                                                                                    $first
     * @param Closure(MaxOutputTokensException|VerdictUnreadable|ChangesWithoutFindings|ApprovalWithoutRead|ProviderUnreachable|IncompleteStreamException): Verdict $retry
     */
    private function retriedOnce(Closure $first, Closure $retry): Verdict
    {
        try {
            return $first();
        } catch (MaxOutputTokensException|VerdictUnreadable|ChangesWithoutFindings|ApprovalWithoutRead|ProviderUnreachable|IncompleteStreamException $failure) {
            return $this->afterTheFirstTry(fn (): Verdict => $retry($failure));
        }
    }

    // The first try may have asked a model, so a lock before the second try's own call must not start the whole review again and pay for the first one twice.
    /**
     * @param Closure(): Verdict $retry
     */
    private function afterTheFirstTry(Closure $retry): Verdict
    {
        try {
            return $retry();
        } catch (LockedBeforeTheCall $locked) {
            throw $locked->lock;
        }
    }

    // Blocked only once no try is left, so every cut try is recorded in the ledger before the reviewer ends with the last cut's reason. The fallback pair goes only with a verdict the model gave, so a verdict row names the router provider that really answered (issue #3125); a cut is blocked here without it, because no answer arrived and its evidence already names the call. By the selection's own pin rule, so an unpinned alias or a routing policy is never named as a pinned provider.
    /**
     * @param Closure(): Verdict $review
     */
    private function reviewedBy(ResolvedModel $answering, ResolvedModel $configured, Closure $review): VendorReview
    {
        $substitute = $this->substituteOf($configured, $answering);

        try {
            $verdict = $review();
        } catch (IncompleteStreamException $incomplete) {
            return new VendorReview(Verdict::incompleteStream($incomplete->getMessage(), $this->evidenceOfCut($answering, $incomplete)), $substitute?->provider, $substitute?->model);
        } catch (ApprovalWithoutRead $unread) {
            // Given as the verdict when no retry had time left, because a refused approval is Intakt's answer, never a failure of the reviewer.
            $verdict = $unread->refusal;
        }

        $fallback = $answering->isPinnedFallbackOf($configured);

        return new VendorReview($verdict, $substitute?->provider, $substitute?->model, $fallback ? $answering->model : null, $fallback ? $configured->model : null);
    }

    // Read from the model chosen before the review, never from its text, so a reviewer cannot claim to be a substitute; against the configured model, because a disabled one is substituted too.
    private function substituteOf(ResolvedModel $configured, ResolvedModel $answering): ?ResolvedModel
    {
        // Not a pinned fallback, because the same model owes no catch-up.
        return $answering->isTheSameModelAs($configured) ? null : $answering;
    }

    // Kept on the finding, because the message alone cannot tell a provider that cut the stream from a platform or an Intakt check that misread a complete one (issue #1964); every try asks the same provider and model.
    private function evidenceOfCut(ResolvedModel $answering, IncompleteStreamException $cut): Evidence
    {
        return new Evidence(
            sprintf('the call to %s, model %s', $answering->provider->value, $answering->model),
            $cut instanceof StreamEndedEarly ? $cut->described() : sprintf('cut by: %s, outside a counted stream', StreamCutBy::Platform->value),
        );
    }

    // The job's own usage settles the call, because the platform is never called for it; a job that reported none is left unsettled, never settled as zero.
    /**
     * @param Closure(): JobVerdict $review
     */
    private function jobVerdictOn(ResolvedModel $answering, UsageReservation $reservation, Closure $review): Verdict
    {
        try {
            $answer = $review();
            // Boundary: leaves the call unsettled and rethrows it typed, because any job failure must reach the callers as a vendor failure.
        } catch (Throwable $failure) {
            $this->usage->leaveUnsettled($reservation, $failure);

            throw $this->typed($failure);
        }

        if ([] === $answer->usage) {
            $this->usage->leaveUnsettled($reservation, JobReportedNoUsage::inItsOutput());
        } else {
            $this->usage->settleReported($reservation, $answer->usage, $answer->account);
        }

        return $this->jobReadOrRefused($answering, $answer, $this->namingAFinding($answer->verdict()));
    }

    // Only a subscription CLI in the app's own process is given the review server, because every other provider reaches it through the reviewer's own toolbox and a review job's CLI reads its checkout directly; the judge reads no repository.
    /**
     * @return array<string, mixed>
     */
    private function serverOptions(ResolvedModel $answering, ReviewRequest $request): array
    {
        $round = $request->conversation->round;

        if ($answering->provider->readsTheCheckout() || !$round instanceof Uuid) {
            return [];
        }

        return [ReviewServerAccess::OPTION => $this->servers->forRound($round)];
    }

    // Only a subscription CLI keeps a session it can resume; any other provider starts afresh, so a review is never continued on another vendor's session.
    /**
     * @return array<string, AgentSession>
     */
    private function sessionOptions(ResolvedModel $answering, ReviewRequest $request): array
    {
        $session = $request->agentSession;

        return $answering->provider->readsTheCheckout() || !$session instanceof AgentSession ? [] : [AgentSession::OPTION => $session];
    }

    private function verdictThrough(TierRoutedPlatform $platform, UsageReservation $reservation, ReviewRequest $request): Verdict
    {
        try {
            $verdict = $this->reviewer->review($request, $platform, $platform->answering);
        } catch (VerdictUnreadable $unreadable) {
            // Settled, because the call ended with an answer and its usage is known.
            $this->usage->settle($reservation, ...$platform->rounds());

            throw $unreadable;
            // Boundary: ends the call's reservation and rethrows it typed, because any provider failure must reach the callers as a vendor failure.
        } catch (Throwable $failure) {
            throw $this->unanswered($platform, $reservation, $failure);
        }

        // No model is asked by a reviewer that lists no tools, so a lock on its row is still one before the call.
        if ($platform->wasAsked()) {
            $this->usage->settle($reservation, ...$platform->rounds());
        } else {
            $this->settleUnasked($reservation);
        }

        return $this->readOrRefused($platform, $this->namingAFinding($verdict));
    }

    // Left unsettled, never settled as well, so the call's usage is counted once, also for a cut stream; a lock before the platform was asked has none to count.
    private function unanswered(TierRoutedPlatform $platform, UsageReservation $reservation, Throwable $failure): Throwable
    {
        if ($failure instanceof RetryableException && !$platform->wasAsked()) {
            return $this->lockedBeforeTheCall($reservation, $failure);
        }

        $this->usage->leaveUnsettled($reservation, $failure, ...$platform->rounds());

        return $this->typed($failure);
    }

    // Refused after the usage is settled, because the call itself finished and was paid for.
    private function namingAFinding(Verdict $verdict): Verdict
    {
        return $verdict->withholdsApprovalWithoutFinding() ? throw ChangesWithoutFindings::fromTheReviewer() : $verdict;
    }

    // Decided in plain code like readOrRefused(), because a mounted checkout is no read: a Claude Code job's approve counts only when its CLI's own events show a file of the checkout read, a Codex job's only when its typed citations name a line the diff in its prompt adds (JobVerdict::counted()).
    private function jobReadOrRefused(ResolvedModel $answering, JobVerdict $answer, Verdict $verdict): Verdict
    {
        return $answer->counted($verdict, $answering->provider);
    }

    private function judgementOn(ResolvedModel $answering, UsageReservation $reservation, VerdictStepRequest $request): VerdictStepCall
    {
        $platform = new TierRoutedPlatform($this->tiers, $answering);

        try {
            $judgement = $this->verdictStep->decide($request, $platform, $answering->model);
        } catch (IncompleteStreamException $incomplete) {
            // A cut-off stream is an answer that cannot be read, so every blocking finding acts.
            $this->usage->leaveUnsettled($reservation, $incomplete, ...$platform->rounds());

            return VerdictStepCall::everyBlockingFindingActs($request->findings);
            // Boundary: leaves the call unsettled and rethrows it typed, because any provider failure must reach the callers as a vendor failure.
        } catch (Throwable $failure) {
            $this->usage->leaveUnsettled($reservation, $failure, ...$platform->rounds());

            throw $this->typed($failure);
        }

        $this->usage->settle($reservation, ...$platform->rounds());

        return $judgement;
    }

    // Decided here in plain code, because a reviewer that never saw the change can still answer approve; per call, because a subscription CLI in the app's own process reads the change only through the review server this call gave it.
    private function readOrRefused(TierRoutedPlatform $platform, Verdict $verdict): Verdict
    {
        $ownTools = $platform->answering->provider->readsTheCheckout();

        // A dissent that could converge is proved as an approval would be, never refused: a reviewer reading through its own tools has read the checkout, a subscription CLI only through this call's review server.
        if (!$verdict->mayConverge() && (!$verdict->mayCountAsApproval() || $ownTools)) {
            return $verdict;
        }

        return $verdict->countedAsRead($ownTools || $this->readHere($platform) ? ApprovalProof::CheckoutRead : null, Verdict::unreadApproval());
    }

    private function readHere(TierRoutedPlatform $platform): bool
    {
        $access = $platform->options[ReviewServerAccess::OPTION] ?? null;

        return $access instanceof ReviewServerAccess && $this->readInThisCall($access, ...$platform->rounds());
    }

    // The call must show a read in its own events, because being given the server does not make the CLI use it.
    private function readInThisCall(ReviewServerAccess $access, DeferredResult ...$rounds): bool
    {
        return array_any($rounds, static fn (DeferredResult $round): bool => ($raw = $round->getRawResult()) instanceof ReviewServerReads && $raw->readThrough($access));
    }

    private function typed(Throwable $failure): Throwable
    {
        return TypedProviderFailure::of($failure);
    }
}
