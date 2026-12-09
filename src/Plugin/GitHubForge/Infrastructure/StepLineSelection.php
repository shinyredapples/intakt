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
    private bool $namedEchoSeen = false;

    // Takes the own echo's count in the start second and the step's name from the caller, because only the job's step list shows which echo opens the step.
    public function __construct(private readonly LogMoment $start, private readonly ?int $ownEcho, private readonly string $stepName)
    {
    }

    // Not yet while the step's own echo can still come in its start second, because that echo drops what came before it.
    public function isComplete(): bool
    {
        return self::MAX_LINES === count($this->excerpt ?? [])
            && (null === $this->ownEcho || $this->namedEchoSeen || !$this->inTheStartSecond);
    }

    public function take(LogMoment $moment, string $text): void
    {
        $visible = (string) preg_replace(self::ANSI_ESCAPE, '', $text);
        $echo = str_starts_with($visible, self::COMMAND_ECHO);
        $this->inCommandEcho = $echo || ($this->inCommandEcho && !str_starts_with($visible, self::GROUP_END));
        $this->inTheStartSecond = $moment->sharesTheWholeSecondOf($this->start);
        if ($echo && $this->inTheStartSecond && $this->startsTheStep($visible)) {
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

    // A later echo with the step's name starts it instead of echo k+1, because an earlier composite step prints inner echoes too.
    private function startsTheStep(string $visible): bool
    {
        ++$this->echoesInTheStartSecond;
        if (null === $this->ownEcho || $this->namedEchoSeen || $this->echoesInTheStartSecond < $this->ownEcho) {
            return false;
        }

        $this->namedEchoSeen = '##[group]'.$this->stepName === $visible;

        return $this->namedEchoSeen || $this->echoesInTheStartSecond === $this->ownEcho;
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
