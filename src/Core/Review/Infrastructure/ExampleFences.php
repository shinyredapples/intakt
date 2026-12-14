<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Fenced examples are cut out up to their closing fence or the end of the task, because an example decides nothing and an unclosed fence must not let its text count. Indents are measured from the enclosing list item's content column, as Markdown does, so an example under a numbered or nested item is still a fence.
final readonly class ExampleFences
{
    private const string OPENER = '/^([`~])\1{2,}+/';
    private const string LIST_MARKER = '/^(?:\d{1,9}[.)]|[-*+])( *)/';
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
        $item = $opens ? $this->itemColumn($text, $indent) : null;

        if (null !== $item) {
            $columns[] = $base = $item[0];
            $text = $item[1];
            $opens = $item[2];
        }

        $isOpener = $opens && 1 === preg_match(self::OPENER, $text, $opener);

        return [$columns, $isOpener ? ['character' => $opener[1], 'run' => strlen($opener[0]), 'base' => $base] : null];
    }

    // A marker followed by more than four spaces starts its content one space after it, so a fence there is indented code.
    /**
     * @return array{int, string, bool}|null
     */
    private function itemColumn(string $text, int $indent): ?array
    {
        if (1 !== preg_match(self::LIST_MARKER, $text, $marker) || ('' === $marker[1] && '' !== trim($text, '-*+0123456789.) '))) {
            return null;
        }

        $spaces = strlen($marker[1]);
        $gap = 0 === $spaces || $spaces > 4 ? 1 : $spaces;

        return [$indent + strlen($marker[0]) - $spaces + $gap, ltrim(substr($text, strlen($marker[0]))), $spaces <= 4];
    }
}
