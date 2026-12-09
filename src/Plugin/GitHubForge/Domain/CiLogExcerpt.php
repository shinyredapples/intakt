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
    // Stripped, because GitHub starts every log line with the moment it was written, which tells the Developer nothing about the failure; the second is kept for the step's window.
    private const string TIMESTAMP = '/^\x{FEFF}?(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.\d+)?Z ?/u';
    private const string SECOND = 'Y-m-d\TH:i:s';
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
        $from = $this->secondOf($step?->startedAt);
        $until = $this->secondOf($step?->completedAt);
        $lines = [];
        $moment = null;
        foreach ($this->rawLinesOf($log) as $line) {
            // A line without a moment continues the line before it, so it belongs to that line's step.
            $moment = 1 === preg_match(self::TIMESTAMP, $line, $match) ? $match[1] : $moment;
            if (null === $from || null === $until || (null !== $moment && $moment >= $from && $moment <= $until)) {
                $lines[] = $this->cleaned($line);
            }
        }

        return $lines;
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

    private function secondOf(?DateTimeImmutable $moment): ?string
    {
        return $moment?->setTimezone(new DateTimeZone('UTC'))->format(self::SECOND);
    }

    /**
     * @return list<string>
     */
    private function rawLinesOf(string $log): array
    {
        $split = preg_split('/\R/u', mb_scrub($log, 'UTF-8'));

        return false === $split ? [] : $split;
    }
}
