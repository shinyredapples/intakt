<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Keeps no more than the excerpt and the last lines, because a step's log can be far longer than its excerpt.
#[Exclude]
final class StepLineSelection
{
    // Enough for the line that names a failure and the trace under it, because the cap on characters comes with delivery.
    private const int MAX_LINES = 20;
    private const string FAILURE = '/\b(?:errors?|fail(?:ed|ures?)?|fatal|expected|exception)\b|AssertionError/i';
    // Set aside before looking for a failure, because a count of none such as `0 errors` or `Failures: 0` reports that nothing failed.
    private const string NONE_COUNTED = '/\b(?:0|no)\s+(?:errors?|fail(?:ed|ures?)|exceptions?)\b|\b(?:errors?|failures?|exceptions?)\s*[:=]\s*0(?!\.?\w)/i';
    private const string MARKER = '##[';
    private const string ERROR_MARKER = '##[error]';
    private const string COMMAND_ECHO = '##[group]Run ';
    private const string GROUP_END = '##[endgroup]';
    // Taken out before a line is classified, tracked for key blocks or redacted, because any escape or control byte can hide a word, a marker or a private key's label from those.
    // In order: a string sequence (OSC, DCS, SOS, PM, APC) up to its bell, string terminator or the end of the line; a control sequence, 7-bit or UTF-8 encoded 8-bit, up to its own final byte (`~` too); any other escape with its final byte; a lone C1 control; each C0 byte but tab and line feed, and DEL. No part spans an `ESC`, so the scan stays linear.
    public const string TERMINAL_CONTROL = '/\e[\]PX^_][^\e\x07]*+(?:\x07|\e\\\\)?|(?:\e\[|\xC2\x9B)[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E]|\e[\x20-\x2F]*+[\x30-\x7E]|\xC2[\x80-\x9F]|[\x00-\x08\x0B-\x1F\x7F]/';

    // Each line is kept with whether a private key block was open before it, because only the first kept line decides whether the selection goes out.
    /** @var list<array{string, bool}> */
    private array $last = [];
    /** @var list<array{string, bool}>|null */
    private ?array $excerpt = null;
    private bool $inCommandEcho = false;
    private bool $inTheStartSecond = false;
    private readonly PrivateKeyBlock $keyBlock;

    // Takes from the caller whether an earlier step can have printed in the start second, and where an earlier step's output ended exactly, because only the job's step list shows it.
    public function __construct(private readonly LogMoment $start, private readonly StartSecond $startSecond, private readonly ?LogMoment $earlierEnd)
    {
        $this->keyBlock = new PrivateKeyBlock();
    }

    // Not yet while a later echo of a shared start second can still come, because each such echo drops what came before it.
    public function isComplete(): bool
    {
        return self::MAX_LINES === count($this->excerpt ?? [])
            && (StartSecond::Own === $this->startSecond || !$this->inTheStartSecond);
    }

    /**
     * @throws ForgeReadFailed
     */
    public function readBeforeTheStep(string $text): void
    {
        $this->keyBlock->startsInside($text, $this->visible($text));
    }

    /**
     * @throws ForgeReadFailed
     */
    public function take(LogMoment $moment, string $text): void
    {
        $visible = $this->visible($text);
        $inKeyBlock = $this->keyBlock->startsInside($text, $visible);
        // Left out, because a line at or before an earlier step's exact completion is that step's output, echo or not.
        if ($this->earlierEnd instanceof LogMoment && !$this->earlierEnd->isBefore($moment)) {
            return;
        }

        $echo = str_starts_with($visible, self::COMMAND_ECHO);
        $this->inCommandEcho = $echo || ($this->inCommandEcho && !str_starts_with($visible, self::GROUP_END));
        $this->inTheStartSecond = $moment->sharesTheWholeSecondOf($this->start);
        // Every echo of a shared start second starts over, because an earlier step can print no echo (`Set up job`) or several (a composite step), so only the last one can be the step's own.
        if ($echo && $this->inTheStartSecond && StartSecond::Shared === $this->startSecond) {
            [$this->last, $this->excerpt] = [[], null];
        }

        $line = [$text, $inKeyBlock];
        $this->last = array_slice([...$this->last, $line], -self::MAX_LINES);
        $this->excerpt = $this->excerptWith($line, $visible);
    }

    /**
     * @return list<string>|null
     */
    public function lines(): ?array
    {
        $selection = $this->excerpt ?? $this->last;
        // Withheld, because redaction finds a key block by its begin line, and such a selection leaves that line out.
        if ($selection[0][1] ?? false) {
            return null;
        }

        return array_map(static fn (array $line): string => $line[0], $selection);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function visible(string $text): string
    {
        return preg_replace(self::TERMINAL_CONTROL, '', $text) ?? throw new ForgeReadFailed('GitHub answered a log line this forge cannot read its terminal controls from.');
    }

    /**
     * @param array{string, bool} $line
     *
     * @return list<array{string, bool}>|null
     */
    private function excerptWith(array $line, string $visible): ?array
    {
        if (null === $this->excerpt) {
            return $this->namesAFailure($visible) ? [$line] : null;
        }

        return count($this->excerpt) < self::MAX_LINES ? [...$this->excerpt, $line] : $this->excerpt;
    }

    // An error marker counts inside a `Run ` group too, because only the runner writes it and a group the workflow opens with `Run ` in its title looks like an echo.
    private function namesAFailure(string $text): bool
    {
        if (str_starts_with($text, self::ERROR_MARKER)) {
            return true;
        }

        return !$this->inCommandEcho
            && !str_starts_with($text, self::MARKER)
            && 1 === preg_match(self::FAILURE, (string) preg_replace(self::NONE_COUNTED, '', $text));
    }
}
