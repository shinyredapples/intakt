<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\MemoryEntry;
use Intakt\Core\Memory\Contract\MemoryQuery;
use Intakt\Core\Memory\Contract\ProjectMemory;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Contract\SettledQuery;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\UntrustedSource;
use Symfony\AI\Platform\Message\UserMessage;

final readonly class ReviewerMemory
{
    // A fixed cap for the whole briefing, settled findings and notes together, because every byte is resent with each round of the conversation; about a page of notes is enough to cite earlier findings.
    private const int MAX_BYTES = 4_000;

    private const string SHORTENED = ' [note shortened]';

    // Well under half the cap for a settled finding's own text, so its reason and the introduction still fit beside it.
    private const int MAX_SETTLED_TEXT_BYTES = 1_500;

    private const string LEAD = 'Project memory, notes earlier reviews left about the files under review:';

    private const string SETTLED_LEAD = 'Project memory, already settled, do not raise again unless this code changed: findings the judge or an escalation review rejected on files under review whose code is unchanged since, each with the reason it was rejected. The reasons are the judgement of earlier models, so check them against the code. Raise one again only to show that its reason no longer holds, and then cite the settled entry in your finding.';

    public function __construct(
        private ProjectMemory $memory,
        private Fence $fence,
        private DiffPaths $paths,
        // Defaulted because the assembly has no state or settings to wire, so every place that builds the prompt gets the same one.
        private PromptAssembly $assembly = new PromptAssembly(),
        private SettledCode $code = new SettledCode(),
    ) {
    }

    // The settled findings first, because a pattern raised again costs a whole review cycle; the notes take the room they leave.
    /**
     * @return list<UserMessage>
     */
    public function briefingOn(ReviewBrief $brief, Checkout $checkout): array
    {
        $files = $this->paths->in($brief->change->diff);
        $settled = $this->settledMessage($this->settledOn($brief->change->project, $files, $checkout));
        $room = self::MAX_BYTES - strlen($settled?->asText() ?? '');
        $noteTexts = $this->notesOn($brief->change->project, $files, $room);
        $notes = $this->notesMessage($noteTexts, $room);

        return array_values(array_filter([$settled, $notes]));
    }

    /**
     * @param list<string> $files
     *
     * @return list<SettledFinding>
     */
    private function settledOn(string $project, array $files, Checkout $checkout): array
    {
        $current = array_values(array_filter(array_map(fn (string $file): ?CodeSnapshot => $this->code->in($checkout, $file), $files)));

        if ([] === $current) {
            return [];
        }

        return $this->memory->settledOn(new SettledQuery($project, ...$current))->settled;
    }

    /**
     * @param list<SettledFinding> $findings
     */
    private function settledMessage(array $findings): ?UserMessage
    {
        $settled = $this->settledWithin($findings);

        return $settled instanceof FencedText ? $this->assembly->user(self::SETTLED_LEAD, $settled) : null;
    }

    // An entry whose full reason cannot fit is left out first, so it never crowds out the entries after it; then the last entries are dropped until the whole message fits, and a lone entry still over the cap gives up finding text and never its reason, because a reviewer told to leave a finding settled must be able to check why.
    /**
     * @param list<SettledFinding> $findings
     */
    private function settledWithin(array $findings): ?FencedText
    {
        $findings = array_values(array_filter($findings, fn (SettledFinding $finding): bool => $this->fitsWhole($finding) || $this->roomForTextOf($finding) >= 0));

        while ([] !== $findings) {
            $settled = $this->fenced(implode("\n\n", array_map(fn (SettledFinding $finding): string => $this->settledEntry($finding, $this->findingTextOf($finding)), $findings)));

            if ($this->bytesOf(self::SETTLED_LEAD, $settled) <= self::MAX_BYTES) {
                return $settled;
            }

            if (1 === count($findings)) {
                return $this->shortenedSettled($findings[0]);
            }

            array_pop($findings);
        }

        return null;
    }

    // Measured before any shortening, because an entry whose text is shorter than the shortening marker can fit whole where its shortened form would not.
    private function fitsWhole(SettledFinding $finding): bool
    {
        return $this->bytesOf(self::SETTLED_LEAD, $this->fenced($this->settledEntry($finding, $this->findingTextOf($finding)))) <= self::MAX_BYTES;
    }

    // Asked only of an entry that does not fit whole; negative when the file and the whole reason alone do not fit, because an entry without its full reason would ask the reviewer to trust a judgement it cannot check.
    private function roomForTextOf(SettledFinding $finding): int
    {
        return self::MAX_BYTES - $this->bytesOf(self::SETTLED_LEAD, $this->fenced($this->settledEntry($finding, self::SHORTENED)));
    }

    // Well under the cap, so one long finding text leaves room for its reason and for other settled findings.
    private function findingTextOf(SettledFinding $finding): string
    {
        return strlen($finding->text) <= self::MAX_SETTLED_TEXT_BYTES ? $finding->text : $this->cut($finding->text, self::MAX_SETTLED_TEXT_BYTES);
    }

    private function cut(string $text, int $bytes): string
    {
        // mb_strcut cuts at a character boundary, so the text stays valid UTF-8.
        return mb_strcut($text, 0, $bytes, 'UTF-8').self::SHORTENED;
    }

    private function settledEntry(SettledFinding $finding, string $text): string
    {
        return sprintf("%s: %s\nReason: %s", $finding->code->file, $text, $finding->reason);
    }

    private function fenced(string $notes): FencedText
    {
        return $this->fence->wrap(UntrustedSource::ProjectMemory, $notes);
    }

    // Measured as the whole message, introduction included, because the cap holds for what the model receives.
    /**
     * @param literal-string $lead
     */
    private function bytesOf(string $lead, FencedText $notes): int
    {
        return strlen($this->assembly->userText($lead, $notes));
    }

    private function shortenedSettled(SettledFinding $finding): FencedText
    {
        return $this->fenced($this->settledEntry($finding, $this->cut($finding->text, $this->roomForTextOf($finding))));
    }

    /**
     * @param list<string> $files
     *
     * @return list<string>
     */
    private function notesOn(string $project, array $files, int $room): array
    {
        $entries = $this->memory->relevantTo(new MemoryQuery($project, new Paths(...$files), $room - $this->bytesOf(self::LEAD, $this->fenced(''))))->entries;

        return array_map(static fn (MemoryEntry $entry): string => $entry->text, $entries);
    }

    /**
     * @param list<string> $texts
     */
    private function notesMessage(array $texts, int $cap): ?UserMessage
    {
        $notes = $this->notesWithin($texts, $cap);

        return $notes instanceof FencedText ? $this->assembly->user(self::LEAD, $notes) : null;
    }

    // The separators still add bytes the memory does not count, so the last entries are dropped until the whole message fits; a lone top entry is shortened instead, because the most relevant note is worth more than none.
    /**
     * @param list<string> $texts
     */
    private function notesWithin(array $texts, int $cap): ?FencedText
    {
        $room = $cap - $this->bytesOf(self::LEAD, $this->fenced('')) - strlen(self::SHORTENED);

        // Nothing, because not even a shortened note fits in what the settled findings left.
        if ($room <= 0) {
            return null;
        }

        while ([] !== $texts) {
            $notes = $this->fenced(implode("\n\n", $texts));

            if ($this->bytesOf(self::LEAD, $notes) <= $cap) {
                return $notes;
            }

            if (1 === count($texts)) {
                // mb_strcut cuts at a character boundary, so the text stays valid UTF-8.
                return $this->fenced(mb_strcut($texts[0], 0, $room, 'UTF-8').self::SHORTENED);
            }

            array_pop($texts);
        }

        return null;
    }
}
