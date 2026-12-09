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

    /** @var list<string> */
    private array $last = [];
    /** @var list<string>|null */
    private ?array $excerpt = null;
    private bool $inCommandEcho = false;
    private bool $echoedInTheStartSecond = false;
    private bool $inTheStartSecond = false;

    public function __construct(private readonly LogMoment $start)
    {
    }

    // A full excerpt can still be dropped while the step's own command echo may come later in a whole-second start.
    public function isComplete(): bool
    {
        return self::MAX_LINES === count($this->excerpt ?? []) && ($this->echoedInTheStartSecond || !$this->inTheStartSecond);
    }

    public function take(LogMoment $moment, string $text): void
    {
        $echo = str_starts_with($text, self::COMMAND_ECHO);
        $this->inCommandEcho = $echo || ($this->inCommandEcho && !str_starts_with($text, self::GROUP_END));
        $this->inTheStartSecond = $moment->sharesTheWholeSecondOf($this->start);
        if ($echo && $this->inTheStartSecond && $this->startsTheStep()) {
            [$this->last, $this->excerpt] = [[], null];
        }

        $this->last = array_slice([...$this->last, $text], -self::MAX_LINES);
        $this->excerpt = $this->excerptWith($text);
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        return $this->excerpt ?? $this->last;
    }

    // In a whole-second start the step's own command echo drops the step before's lines of that second. Only its first echo
    // there, or a later one while nothing named a failure (a fast step before echoed first), can be that echo: a later
    // echo of a composite step's cleanup must not drop the failure above it.
    private function startsTheStep(): bool
    {
        $first = !$this->echoedInTheStartSecond;
        $this->echoedInTheStartSecond = true;

        return $first || null === $this->excerpt;
    }

    /**
     * @return list<string>|null
     */
    private function excerptWith(string $text): ?array
    {
        if (null === $this->excerpt) {
            return !$this->inCommandEcho && $this->namesAFailure($text) ? [$text] : null;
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
