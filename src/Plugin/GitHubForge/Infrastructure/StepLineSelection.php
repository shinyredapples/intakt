<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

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
    // Taken out before a line is classified, because a colour code in front of a word hides the word and a marker from the patterns.
    private const string ANSI_ESCAPE = '/\e\[[^A-Za-z]*[A-Za-z]/';

    /** @var list<string> */
    private array $last = [];
    /** @var list<string>|null */
    private ?array $excerpt = null;
    private bool $inCommandEcho = false;
    private int $echoesInTheStartSecond = 0;
    private bool $inTheStartSecond = false;

    // Takes the own echo's count in the start second from the caller, because only the job's step list shows which echo opens the step.
    public function __construct(private readonly LogMoment $start, private readonly ?int $ownEcho)
    {
    }

    // Not yet while the step's own echo is still to come in its start second, because that echo drops what came before it.
    public function isComplete(): bool
    {
        return self::MAX_LINES === count($this->excerpt ?? [])
            && (null === $this->ownEcho || $this->echoesInTheStartSecond >= $this->ownEcho || !$this->inTheStartSecond);
    }

    public function take(LogMoment $moment, string $text): void
    {
        $visible = (string) preg_replace(self::ANSI_ESCAPE, '', $text);
        $echo = str_starts_with($visible, self::COMMAND_ECHO);
        $this->inCommandEcho = $echo || ($this->inCommandEcho && !str_starts_with($visible, self::GROUP_END));
        $this->inTheStartSecond = $moment->sharesTheWholeSecondOf($this->start);
        if ($echo && $this->inTheStartSecond && $this->startsTheStep()) {
            [$this->last, $this->excerpt] = [[], null];
        }

        $this->last = array_slice([...$this->last, $text], -self::MAX_LINES);
        $this->excerpt = $this->excerptWith($text, $visible);
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->excerpt ?? $this->last;
    }

    // Each step opens with one echo, so any echo but the step's own is an earlier step's or the step's own inner command.
    private function startsTheStep(): bool
    {
        ++$this->echoesInTheStartSecond;

        return $this->echoesInTheStartSecond === $this->ownEcho;
    }

    /**
     * @return list<string>|null
     */
    private function excerptWith(string $text, string $visible): ?array
    {
        if (null === $this->excerpt) {
            return !$this->inCommandEcho && $this->namesAFailure($visible) ? [$text] : null;
        }

        return count($this->excerpt) < self::MAX_LINES ? [...$this->excerpt, $text] : $this->excerpt;
    }

    private function namesAFailure(string $text): bool
    {
        if (str_starts_with($text, self::ERROR_MARKER)) {
            return true;
        }

        return !str_starts_with($text, self::MARKER) && 1 === preg_match(self::FAILURE, (string) preg_replace(self::NONE_COUNTED, '', $text));
    }
}
