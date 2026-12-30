<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Core\Review\Contract\VerdictNeed;
use Intakt\Plugin\Forge\Contract\CommentBodies;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Language\Contract\DependencyFinding;

// The comments the owner reads, in as many parts as the forge's comment limit needs, because the request lists every protected change of the head: docs/design/05-architecture/08-merge.md
final readonly class OwnerAskText
{
    private const string HEADING = '**Waiting for the owner** (head %s)';
    private const string CONTINUED = '**Waiting for the owner** (head %s), continued';
    private const string PROTECTED = 'This head touches protected paths, so it merges only once the owner has approved this head.';
    private const string BOT = 'A dependency bot opened this pull request, so it merges only once the owner has approved this head.';
    private const string DEPENDENCY = 'This head changes dependencies in a way the dependency policy sends to the owner, so it merges only once the owner has approved the change.';
    private const string DEPENDENCY_TOO = 'It also changes dependencies in a way the dependency policy sends to the owner; an approval of this head covers both.';
    private const string DEPENDENCY_UNREAD = 'Intakt could not read whether this head\'s dependency change is routine, so it merges only once the owner has approved this head.';
    private const string DEPENDENCY_UNREAD_TOO = 'Intakt could not read whether this head also changes dependencies in a way only the owner decides; an approval of this head covers that too.';
    private const string EARLY = 'Intakt asks on the first head that shows a change, while CI and the reviews go on. Answer on this head, also after a later push, or on a later head that keeps the change: with an approving review of it or a comment `approve` followed by its full commit id. The answer covers this change and carries to later heads that keep it unchanged; a head that changes it is asked about again.';
    private const string FOUND = 'Found by the dependency policy:';
    private const string UNREADABLE = 'Intakt could not read which paths this head changes, so it counts as protected.';
    private const string LISTED = 'Protected paths:';
    private const string LOOSENS = 'A code reviewer (%s) classed the protected part of this head as loosening.';
    private const string UNCLASSED = 'A code reviewer (%s) gave no valid class for the protected part of this head, which counts as loosening.';
    private const string DISAGREES = 'The security review of this head does not agree that the change keeps or tightens the rules.';
    private const string REASON = 'Their reason, quoted:';
    private const string REASON_LEFT_OUT = 'Their reason cannot be quoted whole here, so it is left out.';
    private const string THIS_HEAD = 'This is about this head alone: what was said of it carries to no later head. Approve it with an approving review or a comment `approve` followed by its full commit id.';
    private const int REASON_BYTES = 2000;
    // The longest run of backticks GitHub reads as the fence of a code span, because the text inside a longer one is no code and its links work.
    private const int LONGEST_FENCE = 80;
    // Bytes per part of the ask, below GitHub's 65536 characters per comment with room for the marker, because a part past the limit is refused and a byte is never fewer characters.
    private const int PART_BYTES = 60000;
    // Each written as an entity, because GitHub renders markdown inside <code>, and a newline, a comment opener, emphasis or an issue link in a file name would forge a line of the ask or hide the rest of it.
    private const string MARKUP = '/[&<>"\'`\\\\*_#\[\]~|!()]/';

    public function __construct(
        private Redactor $redactor,
    ) {
    }

    // With the dependency change beside protected paths too, because one approval of the head answers both. Null for a head whose decisions were never read.
    /**
     * @param ?list<ShownDecision> $shown
     */
    public function of(CommitId $head, ProtectedChanges $changes, ?array $shown): CommentBodies
    {
        return $this->listing($head, $this->introOf($head, $changes, $shown), $this->entriesOf($changes, $shown));
    }

    // The whole request as at the end, because it is then the only one of the head, with the verdict that raised it.
    /**
     * @param ?list<ShownDecision> $shown
     */
    public function ofVerdict(AskAboutVerdict $verdict, ProtectedChanges $changes, ?array $shown): CommentBodies
    {
        return $this->listing($verdict->head, [...$this->introOf($verdict->head, $changes, $shown), '', ...$this->concernOf($verdict)], $this->entriesOf($changes, $shown));
    }

    // Without what the head shows, because a dependency bot's one approval is asked for whatever that is.
    public function ofDependencyBot(CommitId $head): CommentBodies
    {
        return new CommentBodies(implode("\n", [sprintf(self::HEADING, $head->hash), '', self::BOT]));
    }

    // Apart from the request at the end, because a question names one decision and carries to later heads.
    public function question(CommitId $head, ShownDecision $decision): CommentBodies
    {
        $isDependency = OutcomeCause::DependencyChange === $decision->cause;
        $lines = [sprintf(self::HEADING, $head->hash), '', $isDependency ? self::DEPENDENCY : self::PROTECTED, '', self::EARLY];

        $entries = $isDependency ? array_map($this->findingLineOf(...), $decision->findings) : array_map($this->pathLineOf(...), [...$decision->paths]);

        return $this->listing($head, $lines, $this->under($isDependency ? self::FOUND : self::LISTED, $entries));
    }

    /**
     * @param ?list<ShownDecision> $shown
     *
     * @return list<string>
     */
    private function introOf(CommitId $head, ProtectedChanges $changes, ?array $shown): array
    {
        $dependencies = $this->dependenciesIn($shown);
        $lines = [sprintf(self::HEADING, $head->hash), '', match (true) {
            $changes->touchesProtectedPaths() => self::PROTECTED,
            $dependencies instanceof ShownDecision => self::DEPENDENCY,
            default => self::DEPENDENCY_UNREAD,
        }];

        if ($changes->touchesProtectedPaths() && (null === $shown || $dependencies instanceof ShownDecision)) {
            $lines = [...$lines, '', null === $shown ? self::DEPENDENCY_UNREAD_TOO : self::DEPENDENCY_TOO];
        }

        // The reason stays in the ledger, because git's message may name folders of the machine Intakt runs on.
        if (null !== $changes->unreadable) {
            $lines = [...$lines, '', self::UNREADABLE];
        }

        return $lines;
    }

    /**
     * @param ?list<ShownDecision> $shown
     */
    private function dependenciesIn(?array $shown): ?ShownDecision
    {
        return array_find($shown ?? [], static fn (ShownDecision $decision): bool => OutcomeCause::DependencyChange === $decision->cause);
    }

    /**
     * @param ?list<ShownDecision> $shown
     *
     * @return list<string>
     */
    private function entriesOf(ProtectedChanges $changes, ?array $shown): array
    {
        return [
            ...$this->under(self::LISTED, array_map($this->pathLineOf(...), [...$changes->paths])),
            ...$this->under(self::FOUND, array_map($this->findingLineOf(...), $this->dependenciesIn($shown)->findings ?? [])),
        ];
    }

    /**
     * @return list<string>
     */
    private function concernOf(AskAboutVerdict $verdict): array
    {
        $concern = match ($verdict->need) {
            VerdictNeed::LooseningClass => sprintf(self::LOOSENS, $this->spelled((string) $verdict->role)),
            VerdictNeed::MissingClass => sprintf(self::UNCLASSED, $this->spelled((string) $verdict->role)),
            VerdictNeed::SecurityDisagreement => self::DISAGREES,
        };

        return [$concern, ...$this->reasonLinesOf((string) $verdict->reason), '', self::THIS_HEAD];
    }

    // The whole reason, because the owner approves by it. It never holds a failed lookup's or git's own message: a head with one shows no decision.
    private function findingLineOf(DependencyFinding $finding): string
    {
        return '- '.$this->spelled($finding->subject).': '.$this->escaped($finding->reason);
    }

    private function pathLineOf(string $path): string
    {
        return '- '.$this->spelled($path);
    }

    // In one piece with the first entry, so no part ends on a heading.
    /**
     * @param list<string> $entries
     *
     * @return list<string>
     */
    private function under(string $heading, array $entries): array
    {
        return [] === $entries ? [] : ["\n".$heading."\n".$entries[0], ...array_slice($entries, 1)];
    }

    /**
     * @param list<string> $lines
     * @param list<string> $entries
     */
    private function listing(CommitId $head, array $lines, array $entries): CommentBodies
    {
        if ([] === $entries) {
            return new CommentBodies(implode("\n", $lines));
        }

        $parts = [];
        $part = implode("\n", $lines);
        $listed = 0;
        foreach ($entries as $line) {
            // A part ends only after an entry, so no part is posted that lists none.
            if ($listed > 0 && strlen($part) + 1 + strlen($line) > self::PART_BYTES) {
                $parts[] = $part;
                $part = sprintf(self::CONTINUED, $head->hash)."\n";
                $listed = 0;
            }

            $part .= "\n".$line;
            ++$listed;
        }

        return new CommentBodies(...[...$parts, $part]);
    }

    private function spelled(string $name): string
    {
        return '<code>'.$this->escaped($name).'</code>';
    }

    // The judge's reason in a code span on one line, because it is the model's own text and must neither mention anyone, link anywhere nor forge a line of the request, and GitHub links a plain address inside <code> tags. Whole or not at all, because the forge scans only what is posted, and a secret without its end no longer has the shape that gives it away.
    /**
     * @return list<string>
     */
    private function reasonLinesOf(string $reason): array
    {
        // Line breaks and control bytes as a space, never spelled out as in a file name, because a letter next to a secret hides it from the scan too.
        $line = trim((string) preg_replace('/[\x00-\x20\x7F]+/', ' ', mb_scrub($this->redactor->redact($reason), 'UTF-8')));
        $fence = $this->fenceAround($line);

        return match (true) {
            '' === $line => [],
            strlen($line) > self::REASON_BYTES, strlen($fence) > self::LONGEST_FENCE => [self::REASON_LEFT_OUT],
            // Set apart by spaces, which GitHub drops, because a backtick at either end of the reason would otherwise join the fence.
            default => [self::REASON, '> '.$fence.' '.$line.' '.$fence],
        };
    }

    // Longer than every run of backticks in the text, because only a run of the fence's own length ends the code span.
    private function fenceAround(string $line): string
    {
        preg_match_all('/`+/', $line, $runs);

        return str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
    }

    // Control bytes and backslashes spelled out first, so a newline in a name stays on its line; invalid UTF-8 replaced, because git allows any bytes in a file name and the forge takes only text.
    private function escaped(string $text): string
    {
        return (string) preg_replace_callback(self::MARKUP, static fn (array $match): string => '&#'.ord($match[0]).';', mb_scrub(addcslashes($text, "\0..\37\177\\"), 'UTF-8'));
    }
}
