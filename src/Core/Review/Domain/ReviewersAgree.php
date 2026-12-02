<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Plain code decides whether the Code reviewers' verdict step needs a model call, because agreeing reviewers leave the model nothing to sort (docs/design/05-architecture/07-reviews.md); a rule, not a service.
#[Exclude]
final readonly class ReviewersAgree
{
    // CommonMark white space, Unicode mode because a nonbreaking space is prose white space too; a NUL is text, not white space.
    private const string WHITE_SPACE = '/\\s+/u';

    // Matched also inside list items and block quotes, because a tilde fence, an indented code block or a backtick fence that is never closed holds exact text without a later backtick; a closed fence or a nested list item matches too, which costs one model call. Raw HTML and plain quotes are prose, as issue #4055 decides.
    private const string CODE_LINE_START = '/(?:^|[\\r\\n])(?:[ >*+-]|[0-9]+[.)])*(?: {4}|\\t|~{3}|`{3})/';

    /**
     * @param list<Verdict> $verdicts
     */
    public function agree(array $verdicts, string $change): bool
    {
        // One verdict agrees with itself, because a panel where one reviewer answered leaves the model nothing to reconcile.
        if ([] === $verdicts || array_any($verdicts, $this->needsTheModel(...))) {
            return false;
        }

        return $this->everyDecisionIsTheSame($verdicts)
            && $this->everyFindingIsShared($verdicts)
            && $this->everyFindingPassesTheQuoteCheck($verdicts, $change);
    }

    // The P1 and P2 findings every reviewer raised under one decision, so plain code marks them act and the model is asked only about the rest; none when a reviewer failed or names no finding for its changes, because then the reviewers disagree about the change itself.
    /**
     * @param list<Verdict> $verdicts
     * @param list<Finding> $findings
     *
     * @return list<Finding>
     */
    public function sharedBlocking(array $verdicts, array $findings): array
    {
        if ([] === $verdicts || !$this->everyDecisionIsTheSame($verdicts) || array_any($verdicts, static fn (Verdict $verdict): bool => $verdict->isFailedReview() || $verdict->withholdsApprovalWithoutFinding())) {
            return [];
        }

        $everyones = array_intersect(...array_map($this->keysOf(...), $verdicts));

        return array_values(array_filter(
            $findings,
            fn (Finding $finding): bool => Severity::P3 !== $finding->severity && in_array($this->keyOf($finding), $everyones, true),
        ));
    }

    // Each later finding's id with the id of the nearest earlier one that has its severity, file and words, so plain code records one act entry for a defect the reviewers cite at neighboring lines, as a model's same_cause_as does; a distant first citation must not keep a nearby pair apart. CausesInOneHunk and OnePerPlace still bound every link.
    /**
     * @param list<Finding> $findings
     */
    public function sameCauses(array $findings): SameCause
    {
        $earlier = [];
        $causes = new SameCause();

        foreach ($findings as $finding) {
            $key = $this->keyOf($finding);
            $nearest = $this->nearest($finding, $earlier[$key] ?? []);

            if ($nearest instanceof Finding) {
                $causes = $causes->with($finding->id, $nearest->id);
            }

            $earlier[$key][] = $finding;
        }

        return $causes;
    }

    // Sent to the model because a P3 or a follow-up may be deferred and only the model marks defer or reject, and because a failed review gave no verdict to agree with.
    private function needsTheModel(Verdict $verdict): bool
    {
        return [] !== $verdict->follow_ups
            || $verdict->isFailedReview()
            || $verdict->withholdsApprovalWithoutFinding()
            || array_any($verdict->findings, static fn (Finding $finding): bool => Severity::P3 === $finding->severity);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyDecisionIsTheSame(array $verdicts): bool
    {
        return array_all($verdicts, static fn (Verdict $verdict): bool => $verdict->verdict === $verdicts[0]->verdict);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyFindingIsShared(array $verdicts): bool
    {
        $keys = array_map($this->keysOf(...), $verdicts);

        return array_all($keys, static fn (array $theirs): bool => $theirs === $keys[0]);
    }

    /**
     * @param non-empty-list<Verdict> $verdicts
     */
    private function everyFindingPassesTheQuoteCheck(array $verdicts, string $change): bool
    {
        $quotes = new QuotesInChange();

        return array_all($verdicts, static fn (Verdict $verdict): bool => array_all(
            $verdict->findings,
            static fn (Finding $finding): bool => null === $quotes->reasonToDrop($finding, $change),
        ));
    }

    /**
     * @return list<string>
     */
    private function keysOf(Verdict $verdict): array
    {
        // Serialized, so a finding's text cannot forge the boundaries; the file counts because the same wording elsewhere is another finding, the line does not because reviewers point at neighboring lines of one defect.
        $keys = array_values(array_unique(array_map($this->keyOf(...), $verdict->findings)));
        sort($keys);

        return $keys;
    }

    private function keyOf(Finding $finding): string
    {
        return serialize([$finding->severity->value, $finding->file, ...$this->words($finding->text)]);
    }

    /**
     * @return list<string>
     */
    private function words(string $text): array
    {
        // Never lower-cased, because case counts in code; text that is not valid UTF-8 or may hold a fence or an indented code block is compared exactly, so two different texts of either never collapse into one. A check PCRE cannot finish counts as a code block, the safe side.
        if (!mb_check_encoding($text, 'UTF-8') || 0 !== preg_match(self::CODE_LINE_START, $text)) {
            return [$text];
        }

        $first = strpos($text, '`');
        $last = strrpos($text, '`');
        if (false === $first || false === $last || $first === $last) {
            return [trim($this->collapsed($text), ' '), '', ''];
        }

        // White space is collapsed only before the first backtick and after the last, because outside them no Markdown code span starts and the check above kept fences and indented code out; the text between is kept byte for byte, because only a full Markdown parser could tell its spans from its prose and "A B" and "A  B" name different literals. A false "not shared" costs one model call, a false "shared" would skip a needed one.
        return [
            ltrim($this->collapsed(substr($text, 0, $first)), ' '),
            substr($text, $first, $last - $first + 1),
            rtrim($this->collapsed(substr($text, $last + 1)), ' '),
        ];
    }

    // Trimmed by the caller to the space this leaves only, because PHP's default trim list also drops a NUL, which is text and not white space.
    private function collapsed(string $text): string
    {
        return preg_replace(self::WHITE_SPACE, ' ', $text) ?? $text;
    }

    // A tie goes to the citation first in panel order, so the link is the same on every run; a finding without a line is as far as can be.
    /**
     * @param list<Finding> $earlier
     */
    private function nearest(Finding $finding, array $earlier): ?Finding
    {
        $nearest = null;
        $distance = PHP_INT_MAX;

        foreach ($earlier as $candidate) {
            $apart = null === $finding->line || null === $candidate->line ? PHP_INT_MAX : abs($finding->line - $candidate->line);

            if ($candidate->id !== $finding->id && (null === $nearest || $apart < $distance)) {
                $nearest = $candidate;
                $distance = $apart;
            }
        }

        return $nearest;
    }
}
