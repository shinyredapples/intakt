<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Fenced examples are cut out up to their closing fence or the end of the task, because an example decides nothing and an unclosed fence must not let its text count. Indents are measured from the enclosing list item's content column, as Markdown does, so an example under a numbered or nested item is still a fence.
final readonly class ExampleFences
{
    private const string OPENER = '/^([`~])\1{2,}+/';
    private const string LIST_MARKER = '/^(?:\d{1,9}[.)]|[-*+])( *)/';
    private const string THEMATIC_BREAK = '/^(?:(?:\*[ ]*){3,}|(?:-[ ]*){3,}|(?:_[ ]*){3,})$/';
    private const int MOST_INDENT = 3;

    public function without(string $task): string
    {
        $kept = [];
        $columns = [];
        $fence = null;

        foreach (explode("\n", $task) as $raw) {
            $line = str_replace("\t", '    ', $raw);

            [$columns, $fence, $isText] = $this->read($line, $columns, $fence);

            if ($isText) {
                $kept[] = $line;
            }
        }

        return implode("\n", $kept);
    }

    /**
     * @param list<int>                                          $columns
     * @param array{character: string, run: int, base: int}|null $fence
     *
     * @return array{list<int>, array{character: string, run: int, base: int}|null, bool}
     */
    private function read(string $line, array $columns, ?array $fence): array
    {
        if (null !== $fence && !$this->leftItem($line, $fence['base'])) {
            return [$columns, $this->closes($line, $fence) ? null : $fence, false];
        }

        [$columns, $opened] = $this->readOutside($line, $columns);

        return [$columns, $opened, null === $opened];
    }

    private function leftItem(string $line, int $base): bool
    {
        return $base > 0 && '' !== trim($line) && strspn($line, ' ') < $base;
    }

    /**
     * @param array{character: string, run: int, base: int} $fence
     */
    private function closes(string $line, array $fence): bool
    {
        $indent = strspn($line, ' ');
        $closer = '/^'.preg_quote($fence['character'], '/').'{'.$fence['run'].',}[ ]*$/';

        return $indent - $fence['base'] <= self::MOST_INDENT && 1 === preg_match($closer, rtrim(substr($line, $indent), "\r"));
    }

    /**
     * @param list<int> $columns
     *
     * @return array{list<int>, array{character: string, run: int, base: int}|null}
     */
    private function readOutside(string $line, array $columns): array
    {
        $indent = strspn($line, ' ');
        $text = substr($line, $indent);

        while ([] !== $columns && '' !== trim($text) && array_last($columns) > $indent) {
            array_pop($columns);
        }

        $base = array_last($columns) ?? 0;
        $opens = $indent - $base <= self::MOST_INDENT;
        $at = $indent;

        // Markdown lets nested items start on one line, so each marker opens its own content column.
        while ($opens && null !== ($item = $this->itemColumn($text, $at))) {
            $columns[] = $base = $at = $item[0];
            $text = $item[1];
            $opens = $item[2];
        }

        $opener = $opens ? $this->opener($text) : null;

        return [$columns, null === $opener ? null : [...$opener, 'base' => $base]];
    }

    /**
     * @return array{character: string, run: int}|null
     */
    private function opener(string $text): ?array
    {
        if (1 !== preg_match(self::OPENER, $text, $run)) {
            return null;
        }

        // A backtick opener cannot carry a backtick in its info string, or inline code would read as a fence.
        if ('`' === $run[1] && str_contains(substr($text, strlen($run[0])), '`')) {
            return null;
        }

        return ['character' => $run[1], 'run' => strlen($run[0])];
    }

    // A marker followed by more than four spaces starts its content one space after it, so a fence there is indented code.
    /**
     * @return array{int, string, bool}|null
     */
    private function itemColumn(string $text, int $indent): ?array
    {
        $rest = rtrim($text, "\r");

        if (1 === preg_match(self::THEMATIC_BREAK, $rest) || 1 !== preg_match(self::LIST_MARKER, $rest, $marker) || ('' === $marker[1] && strlen($marker[0]) !== strlen(rtrim($rest)))) {
            return null;
        }

        $spaces = strlen($marker[1]);
        $gap = 0 === $spaces || $spaces > 4 ? 1 : $spaces;

        return [$indent + strlen($marker[0]) - $spaces + $gap, ltrim(substr($text, strlen($marker[0]))), $spaces <= 4];
    }
}
