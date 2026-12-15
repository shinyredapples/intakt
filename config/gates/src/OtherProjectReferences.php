<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class OtherProjectReferences
{
    // Because a local mirror clone has no GitHub remote to read the identity from, and composer.json names the same repository.
    private const string THIS_REPOSITORY = 'shinyredapples/intakt';
    private const string OWNER = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})';
    private const string REPOSITORY = '[A-Za-z0-9._-]+';
    // Because GitHub links nothing inside a fenced code block either.
    private const string FENCE = '/^ {0,3}(`{3,}|~{3,})/';
    private const string OPT_IN = '/<!--\s*upstream-link:\s*(?!-->)\S.*?-->/';

    /**
     * @return list<array{int, string}>
     */
    public function in(string $text): array
    {
        $references = [];

        foreach ($this->linesOutsideFences($text) as $number => $line) {
            foreach ($this->referencesOn($this->withoutCodeSpans($line)) as $reference) {
                $references[] = [$number, $reference];
            }
        }

        return $references;
    }

    /**
     * @return array<int, string>
     */
    private function linesOutsideFences(string $text): array
    {
        $kept = [];
        $fence = null;

        foreach (explode("\n", $text) as $index => $line) {
            if (null !== $fence) {
                $fence = $this->closesFence($line, $fence) ? null : $fence;

                continue;
            }

            $fence = $this->opensFence($line);

            if (null === $fence) {
                $kept[$index + 1] = $line;
            }
        }

        return $kept;
    }

    private function closesFence(string $line, string $fence): bool
    {
        return 1 === preg_match('/^ {0,3}'.preg_quote($fence[0], '/').'{'.strlen($fence).',}\s*$/', $line);
    }

    private function opensFence(string $line): ?string
    {
        return 1 === preg_match(self::FENCE, $line, $match) ? $match[1] : null;
    }

    // Because GitHub links nothing inside a code span; a backslash-escaped or unmatched backtick opens none.
    private function withoutCodeSpans(string $line): string
    {
        $kept = '';
        $length = strlen($line);
        $position = 0;

        while ($position < $length) {
            [$part, $position] = $this->nextPart($line, $position);
            $kept .= $part;
        }

        return $kept;
    }

    /**
     * @return array{string, int}
     */
    private function nextPart(string $line, int $position): array
    {
        if ('\\' === $line[$position]) {
            return [substr($line, $position, 2), $position + 2];
        }

        if ('`' !== $line[$position]) {
            return [$line[$position], $position + 1];
        }

        $run = strspn($line, '`', $position);
        $closing = $this->closingRun($line, $position + $run, $run);

        return null === $closing ? [str_repeat('`', $run), $position + $run] : [' ', $closing];
    }

    private function closingRun(string $line, int $from, int $run): ?int
    {
        $found = preg_match('/(?<!`)`{'.$run.'}(?!`)/', $line, $match, PREG_OFFSET_CAPTURE, $from);

        return 1 === $found ? $match[0][1] + $run : null;
    }

    /**
     * @return list<string>
     */
    private function referencesOn(string $line): array
    {
        if (1 === preg_match(self::OPT_IN, $line)) {
            return [];
        }

        $pattern = '~(?<![\w./@-])(?<shorthand>(?<shortOwner>'.self::OWNER.')/(?<shortRepository>'.self::REPOSITORY.')(?:#\d+|@[0-9a-f]{7,40})\b)'
            .'|(?<![\w.-])(?<url>(?:https?://)?(?:www\.)?github\.com/(?<urlOwner>'.self::OWNER.')/(?<urlRepository>'.self::REPOSITORY.')/(?:issues|pull|commit)/\w\S*)~i';
        preg_match_all($pattern, $line, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $references = [];

        foreach ($matches as $match) {
            $repository = ($match['shortOwner'] ?? $match['urlOwner']).'/'.($match['shortRepository'] ?? $match['urlRepository']);

            if (self::THIS_REPOSITORY !== strtolower($repository)) {
                $references[] = (string) ($match['shorthand'] ?? $match['url']);
            }
        }

        return $references;
    }
}
