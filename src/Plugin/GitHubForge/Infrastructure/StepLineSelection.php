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
    // Taken out before a line is classified, because a colour code hides a word or a marker; ECMA-48 byte ranges end it at its own final byte (`~` too) and never span an `ESC`, so the scan stays linear.
    private const string ANSI_ESCAPE = '/\e\[[\x30-\x3F]*+[\x20-\x2F]*+[\x40-\x7E]/';

    /** @var list<string> */
    private array $last = [];
    /** @var list<string>|null */
    private ?array $excerpt = null;
    private bool $inCommandEcho = false;
    private bool $inTheStartSecond = false;
    /** @var list<PrivateKeyBlock> */
    private array $lastKeyBlocks = [];
    private PrivateKeyBlock $excerptKeyBlock = PrivateKeyBlock::Closed;

    // Takes from the caller whether an earlier step can have printed in the start second, and where an earlier step's output ended exactly, because only the job's step list shows it.
    public function __construct(private readonly LogMoment $start, private readonly StartSecond $startSecond, private readonly ?LogMoment $earlierEnd)
    {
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
    public function take(LogMoment $moment, string $text, PrivateKeyBlock $keyBlockBefore): void
    {
        // Left out, because a line at or before an earlier step's exact completion is that step's output, echo or not.
        if ($this->earlierEnd instanceof LogMoment && !$this->earlierEnd->isBefore($moment)) {
            return;
        }

        $visible = preg_replace(self::ANSI_ESCAPE, '', $text) ?? throw new ForgeReadFailed('GitHub answered a log line this forge cannot read its colour codes from.');
        $echo = str_starts_with($visible, self::COMMAND_ECHO);
        $this->inCommandEcho = $echo || ($this->inCommandEcho && !str_starts_with($visible, self::GROUP_END));
        $this->inTheStartSecond = $moment->sharesTheWholeSecondOf($this->start);
        // Every echo of a shared start second starts over, because an earlier step can print no echo (`Set up job`) or several (a composite step), so only the last one can be the step's own.
        if ($echo && $this->inTheStartSecond && StartSecond::Shared === $this->startSecond) {
            [$this->last, $this->lastKeyBlocks, $this->excerpt] = [[], [], null];
        }

        $this->last = array_slice([...$this->last, $text], -self::MAX_LINES);
        $this->lastKeyBlocks = array_slice([...$this->lastKeyBlocks, $keyBlockBefore], -self::MAX_LINES);
        if (null === $this->excerpt) {
            $this->excerptKeyBlock = $keyBlockBefore;
        }

        $this->excerpt = $this->excerptWith($text, $visible);
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->excerpt ?? $this->last;
    }

    public function keyBlockBeforeItsFirstLine(): PrivateKeyBlock
    {
        return null === $this->excerpt ? $this->lastKeyBlocks[0] ?? PrivateKeyBlock::Closed : $this->excerptKeyBlock;
    }

    /**
     * @return list<string>|null
     */
    private function excerptWith(string $text, string $visible): ?array
    {
        if (null === $this->excerpt) {
            return $this->namesAFailure($visible) ? [$text] : null;
        }

        return count($this->excerpt) < self::MAX_LINES ? [...$this->excerpt, $text] : $this->excerpt;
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
