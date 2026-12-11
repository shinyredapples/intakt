<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\DecideRound;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\RoundDecided;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Domain\CausesInOneHunk;
use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Domain\NearestChangedLines;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewersAgree;
use Intakt\Core\Review\Domain\ReviewRound;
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

        [$findings, $dropped] = $this->sortedByChecks($round, $this->rounds->findingsOf($round));
        $judgement = new CausesInOneHunk()->checked($this->judgementOf($round, $findings), $findings, $this->rounds->hunksOf($round));
        $judged = DecidedFindings::of($judgement, $findings, $dropped);
        // Hashed before the round is announced judged, because a listener removes the checkout; the announcement only after a committed judge transition, because a listener drops what an unjudged round still needs, such as its kept snapshot.
        if ($this->rounds->record($round, $judged, $this->rejected->ofJudgement($round, $judgement, $judged))) {
            $this->events->dispatch(new RoundDecided($command->roundId, $round->checkoutRoot()));
        }
    }

    // Before the judge and the act list, so a finding the checkout refutes or one quoting code the change does not hold is neither judged nor merged with a real one at its place; its reason goes with the round.
    /**
     * @param list<Finding> $findings
     *
     * @return array{list<Finding>, list<DroppedFinding>}
     */
    private function sortedByChecks(ReviewRound $round, array $findings): array
    {
        if ([] === $findings) {
            return [[], []];
        }

        $change = $this->rounds->changeOf($round);
        $quotes = new QuotesInChange();
        $kept = [];
        $dropped = [];
        $addedLines = null;

        foreach ($findings as $finding) {
            $refuted = $this->refutedByTheCheckout($round, $finding);

            if ($refuted instanceof DroppedFinding) {
                $dropped[] = $refuted;

                continue;
            }

            // Not for a claim that a name is missing, because it quotes the very name the change lacks, and the checkout found no declaration of it.
            $reason = $this->claimsAMissingName($finding) ? null : $quotes->reasonToDrop($finding, $change);

            if (null === $reason) {
                $kept[] = $finding;

                continue;
            }

            // Read once and only for a round that drops a finding, because most rounds drop none.
            $addedLines ??= $this->rounds->addedLinesOf($round);
            // Redacted, because a changed line may hold a credential and the judge_done row is printed and served as it is stored.
            $dropped[] = DroppedFinding::of($finding, $reason, new NearestChangedLines($this->redactor->redact(...))->forQuotesOf($finding->text, $addedLines));
        }

        return [$kept, $dropped];
    }

    // Searched in the head's checkout while it still exists, which the round's announcement removes, with a bare name resolved in the finding's own file, because only that file says which class it means; the reason is redacted, because the searched name is the reviewer's text and the judge_done row is printed and served as it is stored.
    private function refutedByTheCheckout(ReviewRound $round, Finding $finding): ?DroppedFinding
    {
        $target = $finding->search_target;

        if (!$this->claimsAMissingName($finding) || !$target instanceof SearchTarget || $this->claimsNotImplemented($finding)) {
            return null;
        }

        $claim = $this->claimOf($finding->text, $target->value);
        $declaration = $claim instanceof MissingNameClaim ? $this->rounds->declarationOf($round, $claim, $finding->file) : null;

        return null === $declaration ? null : DroppedFinding::refuted($finding, $this->redactor->redact(sprintf('the checkout declares %s at %s', $target->value, $declaration)));
    }

    private function claimsAMissingName(Finding $finding): bool
    {
        return SearchTargetKind::Name === $finding->search_target?->kind;
    }

    // A declaration proves only that a name exists, so a finding that calls it not implemented, unimplemented or lacking an implementation stays for the verdict step; the wording may only keep a finding, never drop one.
    private function claimsNotImplemented(Finding $finding): bool
    {
        return 1 === preg_match('/implement/i', $finding->text);
    }

    // The claim with the kind word the text gives the searched name, only when the text itself says the name is absent, in a clause that starts with the name ("`Foo` is not declared.") or names it as missing ("missing class Foo"), because a target attached to any other claim, such as an authorization bypass in `Foo::save`, is no proof that the finding is wrong; null keeps the finding, as for any wording this misses. The target's last part alone ("save") is a plain word too ("returns before the missing save"), so it counts only beside a kind ("method save"). Quoted text, a claim after a diagnostic word ("the factory reports a missing class Foo") and a text that also says the name exists are a reported error, not the reviewer's own claim, so they keep the finding.
    private function claimOf(string $text, string $target): ?MissingNameClaim
    {
        $value = preg_replace('/\(\)$/', '', ltrim($target, '\\')) ?? '';
        $full = $this->spelledAsCode($value);
        $last = $this->spelledAsCode(preg_replace('/^.*(?:::|\\\\)/', '', $value) ?? '');
        $own = preg_replace('/"[^"]*"|“[^”]*”/u', '""', $text) ?? '';

        if (1 === preg_match('/(?:'.$full.'|'.$last.')\s+(?:exists|does exist|is (?:declared|defined|present))\b/i', $own)) {
            return null;
        }

        $kind = static fn (string $group): string => '(?<'.$group.'>class|interface|trait|enum|method|function|constant|property|type|case)';
        $name = '(?:(?:'.$kind('before').'\s+)?'.$full.'(?:\s+'.$kind('after').')?|'.$kind('beforeLast').'\s+'.$last.'|'.$last.'\s+'.$kind('afterLast').')';
        $end = '(?=\s*(?:[.,;!)]|$)|\s+(?:anywhere|in|from)\s+(?:the\s+)?(?:head|checkout|change|codebase|repository|branch|diff|project)\b)';
        $absent = '(?:does not exist|doesn\'t exist|is not (?:declared|defined)|is undeclared|is undefined|is missing|is absent|is nowhere declared|cannot be found|is not found)';
        $startsTheClause = '/(?:^|[.;:!?]\s+)(?:(?:the|a|an)\s+)?'.$name.'(?:\s+(?:that|which))?\s+'.$absent.$end.'/i';
        $namedAsMissing = '/(?:\b(?:undefined|undeclared|nonexistent|non-existent|missing)\s+'.$name.'|\bno\s+'.$kind('none').'\s+(?:named\s+|called\s+)?(?:'.$full.'|'.$last.'))'.$end.'/i';
        $diagnostic = '/\b(?:errors?|exceptions?|warnings?|messages?|diagnostics?|reports?|reported|says|said|complains?|complained|throws?|threw|prints?|printed|logs?|logged)\b/i';

        foreach ([$startsTheClause, $namedAsMissing] as $pattern) {
            if (1 === preg_match($pattern, $own, $match, PREG_OFFSET_CAPTURE) && 1 !== preg_match($diagnostic, substr($own, 0, $match[0][1]))) {
                $words = array_filter(array_map(static fn (string $group): string => $match[$group][0] ?? '', ['before', 'after', 'beforeLast', 'afterLast', 'none']), static fn (string $word): bool => '' !== $word);

                return new MissingNameClaim($target, strtolower(array_first($words) ?? ''));
            }
        }

        return null;
    }

    private function spelledAsCode(string $name): string
    {
        return '`?(?<![\w\\\\:])'.preg_quote($name, '/').'(?![\w\\\\:])(?:\(\))?`?';
    }

    /**
     * @param list<Finding> $findings
     */
    private function judgementOf(ReviewRound $round, array $findings): VerdictStepCall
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

        $judgement = $this->judged($round, $toMark);

        return $judgement->withMarks([...$inPlainCode->marks, ...$this->marksAbout($toMark, $judgement)]);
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
     */
    private function judged(ReviewRound $round, array $findings): VerdictStepCall
    {
        try {
            return $this->vendor->judge($round->project(), new VerdictStepRequest($round->task(), $findings, $round->id(), new Paths(...$this->rounds->filesOf($round))));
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
