<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use DateTimeImmutable;
use DateTimeZone;
use NoDiscard;

// Small and clean, because the excerpt holds what a job printed: the lines of the first failed step that name the failure, else its last lines, with terminal sequences, control characters and timestamps stripped: see docs/design/05-architecture/14-threat-model.md#ci-log-excerpts. Lines stay whole until cut(), so redaction and the secret scan see every credential whole.
final readonly class CiLogExcerpt
{
    public const int MAX_LINES = 30;
    public const int MAX_LINE_CHARACTERS = 300;
    // Stripped, because GitHub starts every log line with the moment it was written, which tells the Developer nothing about the failure; the moment is kept for the step's window.
    private const string TIMESTAMP = '/^\x{FEFF}?(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d+))?Z ?/u';
    private const string SECOND = 'Y-m-d\TH:i:s';
    private const int FRACTION_DIGITS = 9;
    // CSI and OSC sequences and the two-character escapes, so no colour or cursor move reaches the excerpt.
    private const string TERMINAL = '/\e(?:\[[0-?]*[ -\/]*[@-~]|\][^\a\e]*+(?:\a|\e\\\\)?|[@-Z\\\\-_])/u';
    // Every control character but the tab, C1 included, because a control byte in a prompt can hide text from a person reading it.
    private const string CONTROL = '/[^\P{Cc}\t]/u';
    private const string FAILURE = '/##\[error\]|\b(?:error|errors|failed|failure|failures|fatal|exception)\b/i';
    // Anywhere in the log, because redaction finds a key only with its header, and a key printed across steps or with its header split by a terminal sequence would leave its body behind.
    private const string PRIVATE_KEY = '/PRIVATE\s*KEY/i';

    // The whole log when the step has no moments, because then no line can be placed in it.
    /**
     * @return list<string>
     */
    #[NoDiscard]
    public function stepLinesOf(string $log, ?FailedStep $step): array
    {
        $from = $this->momentOf($step?->startedAt);
        $until = $this->momentOf($step?->completedAt);
        if (null === $from || null === $until) {
            return array_map($this->cleaned(...), $this->rawLinesOf($log));
        }

        return $this->linesBetween($this->rawLinesOf($log), $from, $until);
    }

    #[NoDiscard]
    public function namesAPrivateKey(string $log): bool
    {
        return 1 === preg_match(self::PRIVATE_KEY, implode("\n", array_map($this->cleaned(...), $this->rawLinesOf($log))));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    #[NoDiscard]
    public function failingOf(array $lines): array
    {
        $lines = array_values(array_filter($lines, static fn (string $line): bool => '' !== trim($line)));
        $failing = array_values(array_filter($lines, static fn (string $line): bool => 1 === preg_match(self::FAILURE, $line)));

        return array_slice([] === $failing ? $lines : $failing, -self::MAX_LINES);
    }

    #[NoDiscard]
    public function cleaned(string $line): string
    {
        $line = mb_scrub($line, 'UTF-8');
        $line = (string) preg_replace(self::TERMINAL, '', $line);
        $line = (string) preg_replace(self::TIMESTAMP, '', $line);

        return rtrim((string) preg_replace(self::CONTROL, '', $line));
    }

    // Only after redaction and the secret scan, because a cut through a credential leaves a fragment neither recognises.
    #[NoDiscard]
    public function cut(string $line): string
    {
        return rtrim(mb_substr($line, 0, self::MAX_LINE_CHARACTERS));
    }

    // Fixed-width text, so moments compare as strings down to the fraction GitHub wrote.
    private function momentOf(?DateTimeImmutable $moment): ?string
    {
        $utc = $moment?->setTimezone(new DateTimeZone('UTC'));

        return $utc instanceof DateTimeImmutable ? $utc->format(self::SECOND).'.'.$this->fraction($utc->format('u')) : null;
    }

    /**
     * @return list<string>
     */
    private function rawLinesOf(string $log): array
    {
        $split = preg_split('/\R/u', mb_scrub($log, 'UTF-8'));

        return false === $split ? [] : $split;
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private function linesBetween(array $lines, string $from, string $until): array
    {
        $latest = $this->latestOf($until);
        $kept = [];
        $moment = null;
        foreach ($lines as $line) {
            // A line without a moment continues the line before it, so it belongs to that line's step.
            $moment = $this->lineMomentOf($line) ?? $moment;
            if (null === $moment || $moment < $from || $moment > $latest) {
                continue;
            }

            // After the step's end second began, the first failing line closes the window, because a later step's cleanup failure cannot be told from the step's own there, and it must never replace the step's failure.
            if ($moment > $until && 1 === preg_match(self::FAILURE, $this->cleaned($line))) {
                break;
            }

            $kept[] = $this->cleaned($line);
        }

        return $kept;
    }

    private function fraction(string $digits): string
    {
        return str_pad(substr($digits, 0, self::FRACTION_DIGITS), self::FRACTION_DIGITS, '0');
    }

    // A whole-second end may stand for any moment of that second, so a line later in it may still be the step's.
    private function latestOf(string $until): string
    {
        $whole = str_repeat('0', self::FRACTION_DIGITS);

        return str_ends_with($until, $whole) ? substr($until, 0, -self::FRACTION_DIGITS).str_repeat('9', self::FRACTION_DIGITS) : $until;
    }

    private function lineMomentOf(string $line): ?string
    {
        return 1 === preg_match(self::TIMESTAMP, $line, $match) ? $match[1].'.'.$this->fraction($match[2] ?? '') : null;
    }
}
