<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use NoDiscard;

// Small and clean, because the excerpt holds what a job printed: the lines that name the failure, else the last lines, with terminal sequences, control characters and timestamps stripped: see docs/design/05-architecture/14-threat-model.md#ci-log-excerpts.
final readonly class CiLogExcerpt
{
    public const int MAX_LINES = 30;
    public const int MAX_LINE_CHARACTERS = 300;
    // Stripped, because GitHub starts every log line with the moment it was written, which tells the Developer nothing about the failure.
    private const string TIMESTAMP = '/^\x{FEFF}?\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z ?/u';
    // CSI and OSC sequences and the two-character escapes, so no colour or cursor move reaches the excerpt.
    private const string TERMINAL = '/\e(?:\[[0-?]*[ -\/]*[@-~]|\][^\a\e]*+(?:\a|\e\\\\)?|[@-Z\\\\-_])/u';
    // Every control character but the tab, C1 included, because a control byte in a prompt can hide text from a person reading it.
    private const string CONTROL = '/[^\P{Cc}\t]/u';
    private const string FAILURE = '/##\[error\]|\b(?:error|errors|failed|failure|failures|fatal|exception)\b/i';

    /**
     * @return list<string>
     */
    #[NoDiscard]
    public function linesOf(string $log): array
    {
        $split = preg_split('/\R/u', mb_scrub($log, 'UTF-8'));
        $lines = array_values(array_filter(
            array_map($this->cleaned(...), false === $split ? [] : $split),
            static fn (string $line): bool => '' !== trim($line),
        ));
        $failing = array_values(array_filter($lines, static fn (string $line): bool => 1 === preg_match(self::FAILURE, $line)));

        return array_slice([] === $failing ? $lines : $failing, -self::MAX_LINES);
    }

    #[NoDiscard]
    public function cleaned(string $line): string
    {
        $line = mb_scrub($line, 'UTF-8');
        $line = (string) preg_replace(self::TERMINAL, '', $line);
        $line = (string) preg_replace(self::TIMESTAMP, '', $line);
        $line = (string) preg_replace(self::CONTROL, '', $line);

        return rtrim(mb_substr($line, 0, self::MAX_LINE_CHARACTERS));
    }
}
