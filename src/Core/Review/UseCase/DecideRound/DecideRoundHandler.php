<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Closure;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Domain\CausesInOneHunk;
use Intakt\Core\Review\Domain\MissingFileOrTestClaim;
use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Domain\NearestChangedLines;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewersAgree;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Infrastructure\DeclarationSearch;
use Intakt\Core\Review\Infrastructure\SoughtName;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountBusy;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

// Runs after the round's completing transaction, never inside it, because the judge call must not hold the round's lock.
#[AsCommandHandler]
final readonly class DecideRoundHandler
{
    public function __construct(
        private DecidedRounds $rounds,
        private Vendor $vendor,
        private EventDispatcherInterface $events,
        private Redactor $redactor,
        private RejectedFindings $rejected,
    ) {
    }

    public function __invoke(DecideRound $command): void
    {
        $round = $this->rounds->toJudge($command->roundId);

        if (!$round instanceof ReviewRound) {
            return;
        }

        $reported = $this->rounds->findingsOf($round);
        $moved = [] === $reported ? [] : $this->rounds->movedClaimIdsOf($round, $reported);
        [$findings, $dropped, $unchanged] = $this->sortedBeforeTheVerdictStep($round, $reported, $moved);
        $judgement = new CausesInOneHunk()->checked($this->movedClaimsDeferred($moved, $this->judgementOf($round, $findings, $unchanged)), $findings, $this->rounds->hunksOf($round));
        $judged = DecidedFindings::of($judgement, $findings, $dropped);
        // Hashed before the round is announced judged, because a listener removes the checkout; the announcement only after a committed judge transition, because a listener drops what an unjudged round still needs, such as its kept snapshot.
        if ($this->rounds->record($round, $judged, $this->rejected->ofJudgement($round, $judgement, $judged))) {
            $this->events->dispatch(new RoundDecided($command->roundId, $round->checkoutRoot()));
        }
    }

    // Before the judge and the act list, so a finding quoting code that neither the change nor, for a P3, the file it names holds, or claiming a name is missing that the head declares, is neither judged nor merged with a real one at its place; its reason goes with the round. A moved claim is never dropped, because its symbol is often one the new head leaves alone, and it must end as defer so its reviewer's vote counts as approval (docs/architecture/review-flow.md#a-repeated-claim-on-a-new-head). A finding that names a missing name, file or test skips the quote check, because its quote is the target it says is absent. The third list names the kept findings about an unchanged line of a file the change does not touch, because the verdict step judges them by a rule of their own.
    /**
     * @param list<Finding> $findings
     * @param list<string>  $moved
     *
     * @return array{list<Finding>, list<DroppedFinding>, list<Finding>}
     */
    private function sortedBeforeTheVerdictStep(ReviewRound $round, array $findings, array $moved): array
    {
        if ([] === $findings) {
            return [[], [], []];
        }

        $change = $this->rounds->changeOf($round);
        $addedLines = null;
        // Read once and only for a round that drops a finding by its quotes, because most rounds drop none.
        $linesAdded = function () use ($round, &$addedLines): array {
            return $addedLines ??= $this->rounds->addedLinesOf($round);
        };
        $kept = [];
        $dropped = [];
        $unchanged = array_values(array_filter($findings, fn (Finding $finding): bool => !in_array($finding->id, $moved, true) && $this->quotesAnUntouchedFile($round, $finding)));

        foreach ($findings as $finding) {
            $drop = match (true) {
                in_array($finding->id, $moved, true), in_array($finding, $unchanged, true) => null,
                SearchTargetKind::Name === $finding->search_target?->kind => $this->refutedOf($round, $finding),
                $finding->search_target instanceof SearchTarget => $this->refutedByTargetOf($round, $finding),
                default => $this->quoteDropOf($finding, $change, $linesAdded),
            };

            if ($drop instanceof DroppedFinding) {
                $dropped[] = $drop;
            } else {
                $kept[] = $finding;
            }
        }

        return [$kept, $dropped, $unchanged];
    }

    // Only a P3, because a P1 or P2 stays on the act list whatever the verdict step marks it, so an old defect would block the change. Only the file the finding names, because a name found anywhere in the head would keep almost any invented quote. Never asked of the change, because one common name the change shares with the quote would hide that the line is unchanged. Not for a touched file, because a local edit there is act (docs/design/05-architecture/07-reviews.md).
    private function quotesAnUntouchedFile(ReviewRound $round, Finding $finding): bool
    {
        $quotes = new QuotesInChange();

        if (Severity::P3 !== $finding->severity || $finding->search_target instanceof SearchTarget || [] === $quotes->countedQuotes($finding->text) || in_array($finding->file, $this->rounds->filesOf($round), true)) {
            return false;
        }

        $named = $this->rounds->headContentOf($round, $finding->file);

        return null !== $named && null === $quotes->reasonToDrop($finding, $named);
    }

    // Null unless the head's checkout declares the name for certain, because an uncertain or failed search proves nothing and the claim then stays for the verdict step. Read before the round is announced judged, because a listener removes the checkout; redacted, because the name comes from the reviewer's text and the judge_done row is printed and served as it is stored.
    private function refutedOf(ReviewRound $round, Finding $finding): ?DroppedFinding
    {
        $sought = $this->claimOf($finding);

        if (!$sought instanceof SoughtName || DeclarationSearch::Declared !== $this->rounds->declarationOf($round, $sought, $finding->file)) {
            return null;
        }

        $name = $sought->classLike.(null === $sought->member ? '' : '::'.$sought->member).($sought->call ? '()' : '');

        return DroppedFinding::refuted($finding, $this->redactor->redact(sprintf('the head declares the %s `%s` that the finding says is missing', '' === $sought->kind ? 'name' : $sought->kind, $name)));
    }

    // Null for any text that is more than the reviewer's own claim that the name is absent: a quoted error or diagnostic, a text that also says the name exists, or a missing call ("`Thing::guard()` is missing, so any user may save"), because a declaration disproves only that the name is undeclared.
    private function claimOf(Finding $finding): ?SoughtName
    {
        $claim = MissingNameClaim::of($finding);

        return $claim instanceof MissingNameClaim ? SoughtName::of($claim) : null;
    }

    // Null unless the head holds the file or declares the test for certain, because an unsafe path, a link, an ambiguous declaration or a gone checkout proves nothing; the claim then stays for the verdict step, quote check skipped. Redacted like a name, because the target comes from the reviewer's text.
    private function refutedByTargetOf(ReviewRound $round, Finding $finding): ?DroppedFinding
    {
        $claim = MissingFileOrTestClaim::of($finding);

        if (!$claim instanceof MissingFileOrTestClaim || DeclarationSearch::Declared !== $this->rounds->targetOf($round, $claim)) {
            return null;
        }

        return DroppedFinding::refuted($finding, $this->redactor->redact(sprintf('the head %s `%s` that the finding says is missing', SearchTargetKind::File === $claim->kind ? 'contains the file' : 'declares the test', $claim->target)));
    }

    /**
     * @param Closure(): list<array{string, int, string}> $linesAdded
     */
    private function quoteDropOf(Finding $finding, string $change, Closure $linesAdded): ?DroppedFinding
    {
        $reason = new QuotesInChange()->reasonToDrop($finding, $change);

        // Redacted, because a changed line may hold a credential and the judge_done row is printed and served as it is stored.
        return null === $reason ? null : DroppedFinding::of($finding, $reason, new NearestChangedLines($this->redactor->redact(...))->forQuotesOf($finding->text, $linesAdded()));
    }

    /**
     * @param list<Finding> $findings
     * @param list<Finding> $unchanged
     */
    private function judgementOf(ReviewRound $round, array $findings, array $unchanged): VerdictStepCall
    {
        // Nothing to mark, so the model is not paid for an empty answer.
        if ([] === $findings) {
            return VerdictStepCall::agreed([], new SameCause());
        }

        $verdicts = $this->everyVerdictOf($round);
        $agree = new ReviewersAgree();

        // Plain code ends the step when the reviewers agree, because the model would have nothing to sort (decision D4 of #4031).
        if ($agree->agree($verdicts, $this->rounds->changeOf($round))) {
            return VerdictStepCall::agreed($findings, $agree->sameCauses($findings));
        }

        // A blocking finding every reviewer raised is act without the model, so a P3 or an unshared finding that still needs a mark is all the model is asked about.
        $shared = $agree->sharedBlocking($verdicts, $findings);
        $toMark = array_values(array_filter($findings, static fn (Finding $finding): bool => !in_array($finding, $shared, true)));
        $inPlainCode = VerdictStepCall::agreed($shared, $agree->sameCauses($shared));

        if ([] === $toMark) {
            return $inPlainCode;
        }

        $judgement = $this->judged($round, $toMark, $unchanged);

        return $judgement->withMarks([...$inPlainCode->marks, ...$this->marksAbout($toMark, $judgement)]);
    }

    // Defer whatever the model or the agreeing reviewers marked, because a moved claim marked act would send the builder back for work the decisions moved to the successor (docs/architecture/review-flow.md#a-repeated-claim-on-a-new-head); only a P3, so a claim the scope no longer holds keeps its mark.
    /**
     * @param list<string> $moved
     */
    private function movedClaimsDeferred(array $moved, VerdictStepCall $judgement): VerdictStepCall
    {
        if ([] === $moved) {
            return $judgement;
        }

        $kept = array_filter($judgement->marks, static fn (DecidedFinding $decided): bool => !in_array($decided->id, $moved, true));

        return $judgement->withMarks([...array_values($kept), ...array_map(static fn (string $id): DecidedFinding => new DecidedFinding($id, Mark::Defer), $moved)]);
    }

    // None unless every reviewer of the round gave a verdict, because one that failed without a verdict is never counted as agreeing or as sharing a finding.
    /**
     * @return list<Verdict>
     */
    private function everyVerdictOf(ReviewRound $round): array
    {
        $verdicts = $this->rounds->verdictsOf($round);

        return count($verdicts) === count($round->reviewers()) ? $verdicts : [];
    }

    /**
     * @param non-empty-list<Finding> $findings
     * @param list<Finding>           $unchanged
     */
    private function judged(ReviewRound $round, array $findings, array $unchanged): VerdictStepCall
    {
        try {
            return $this->vendor->verdictStep($round->project(), new VerdictStepRequest($round->task(), $findings, $round->id(), new Paths(...$this->rounds->filesOf($round)), $unchanged));
        } catch (ProviderRateLimited $limited) {
            throw VerdictStepLimited::after($limited->retryAfterSeconds);
        } catch (VendorAccountBusy|ProviderFailedTransiently) {
            throw VerdictStepLimited::after(null);
        } catch (VendorAccountOut) {
            // No wait, because another account of the vendor is free now.
            throw VerdictStepLimited::after(0);
        }
    }

    // Only the marks for the findings the model was asked about, and no link to another, because a shared blocking finding never goes through the model: an answer naming one must not put a note on it or fold a finding into its entry.
    /**
     * @param non-empty-list<Finding> $asked
     *
     * @return list<DecidedFinding>
     */
    private function marksAbout(array $asked, VerdictStepCall $judgement): array
    {
        $ids = array_map(static fn (Finding $finding): string => $finding->id, $asked);
        $marks = array_filter($judgement->marks, static fn (DecidedFinding $judged): bool => in_array($judged->id, $ids, true));

        return array_values(array_map(
            static fn (DecidedFinding $judged): DecidedFinding => null === $judged->same_cause_as || in_array($judged->same_cause_as, $ids, true)
                ? $judged
                : new DecidedFinding($judged->id, $judged->mark, note: $judged->note),
            $marks,
        ));
    }
}
