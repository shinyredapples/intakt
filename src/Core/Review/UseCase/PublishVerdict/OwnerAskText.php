<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\Paths;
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
    private const string FLOOR = 'This head changes files on a hard floor, so it merges only once the owner has approved it. The approval carries to a rework that hits the same floors on the same paths and leaves each of those files as it is here.';
    private const string FLOORS_LISTED = 'Floor paths:';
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
    // More than the lines before a verdict's list take, the longest reason included, so their length never moves the end of the first part.
    private const int VERDICT_TEXT_BYTES = 5000;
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

    // The whole request as at the end, because it is then the only one of the head, with the verdict that raised it where that is known.
    /**
     * @param ?list<ShownDecision> $shown
     */
    public function ofVerdict(HeadRequest $request, ProtectedChanges $changes, ?array $shown): CommentBodies
    {
        $concern = $request->verdict instanceof AskAboutVerdict ? ['', ...$this->concernOf($request->verdict)] : [];
        $text = implode("\n", [...$this->introOf($request->head, $changes, $shown), ...$concern]);
        // Counted as if the text always had its full room, because a retry leaves the reason out or no longer finds the verdict, and a first part that then held more paths would leave some of them in no comment.
        $groups = $this->grouped($request->head, $this->entriesOf($this->redacted($changes), $shown), max(strlen($text), self::VERDICT_TEXT_BYTES));

        return $this->inParts($request->head, $text, $groups);
    }

    // As the question about the same paths lists them, because the forge's scan would otherwise refuse a request over a key-shaped name on every pass.
    public function redacted(ProtectedChanges $changes): ProtectedChanges
    {
        return $changes->paths->isEmpty() ? $changes : ProtectedChanges::touching(new Paths(...array_map($this->redactor->redact(...), [...$changes->paths])));
    }

    // Without what the head shows, because a dependency bot's one approval is asked for whatever that is.
    public function ofDependencyBot(CommitId $head): CommentBodies
    {
        return new CommentBodies(implode("\n", [sprintf(self::HEADING, $head->hash), '', self::BOT]));
    }

    // Apart from the request at the end, because a question names one decision and carries to later heads.
    public function question(CommitId $head, ShownDecision $decision): CommentBodies
    {
        [$intro, $listed] = match (true) {
            OutcomeCause::DependencyChange === $decision->cause => [self::DEPENDENCY, self::FOUND],
            [] !== $decision->floors => [self::FLOOR, self::FLOORS_LISTED],
            default => [self::PROTECTED, self::LISTED],
        };
        $entries = self::DEPENDENCY === $intro ? array_map($this->findingLineOf(...), $decision->findings) : $this->pathLines($decision->paths, $decision->floors);

        return $this->listing($head, [sprintf(self::HEADING, $head->hash), '', $intro, '', self::EARLY], $this->under($listed, $entries));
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
        $floors = array_merge([], ...array_map(static fn (ShownDecision $decision): array => $decision->floors, $shown ?? []));

        return [
            ...$this->under(self::LISTED, $this->pathLines($changes->paths, $floors)),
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

    // Each path with the floors it hit in plain words, because a bare path does not say what the owner decides.
    /**
     * @param list<FloorHit> $floors
     *
     * @return list<string>
     */
    private function pathLines(Paths $paths, array $floors): array
    {
        return array_map(function (string $path) use ($floors): string {
            // Compared as redacted, because the floors are read from the ledger, which holds no key-shaped name.
            $redacted = $this->redactor->redact($path);
            $hit = array_map(
                static fn (FloorHit $hit): string => match ($hit->floor) {
                    ApprovalFloor::ApprovalSystem => 'approval system floor',
                    ApprovalFloor::Permissions => 'secrets and permissions floor',
                },
                array_filter($floors, static fn (FloorHit $hit): bool => $redacted === $hit->path),
            );

            return '- '.([] === $hit ? '' : implode(' and ', $hit).': ').$this->spelled($path);
        }, [...$paths]);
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
        $text = implode("\n", $lines);

        return $this->inParts($head, $text, $this->grouped($head, $entries, strlen($text)));
    }

    // The entries of each part, with the bytes the first part holds before them. A part ends only after an entry, so no part is posted that lists none.
    /**
     * @param list<string> $entries
     *
     * @return non-empty-list<list<string>>
     */
    private function grouped(CommitId $head, array $entries, int $before): array
    {
        $groups = [];
        $group = [];
        $bytes = $before;
        foreach ($entries as $entry) {
            if ([] !== $group && $bytes + 1 + strlen($entry) > self::PART_BYTES) {
                $groups[] = $group;
                $group = [];
                $bytes = strlen($this->continuationOf($head));
            }

            $group[] = $entry;
            $bytes += 1 + strlen($entry);
        }

        return [...$groups, $group];
    }

    private function continuationOf(CommitId $head): string
    {
        return sprintf(self::CONTINUED, $head->hash)."\n";
    }

    /**
     * @param non-empty-list<list<string>> $groups
     */
    private function inParts(CommitId $head, string $text, array $groups): CommentBodies
    {
        $first = implode("\n", [$text, ...array_shift($groups)]);

        return new CommentBodies($first, ...array_map(fn (array $group): string => implode("\n", [$this->continuationOf($head), ...$group]), $groups));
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
