<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownVisibleText
{
    private const string COMMENT_OPENING = '<!--';
    private const string COMMENT_CLOSING = '-->';
    private const string AUTOLINK_OR_TAG = '/\G(?:<[A-Za-z][A-Za-z0-9.+-]{1,31}:[^<>\x00-\x20]*>'
        .'|<[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*>'
        .'|<[A-Za-z][A-Za-z0-9-]*(?:\s+[A-Za-z_:][A-Za-z0-9_.:-]*(?:\s*=\s*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*\s*\/?>'
        .'|<\/[A-Za-z][A-Za-z0-9-]*\s*>'
        .'|<\?.*?\?>|<![A-Za-z][^>]*>|<!\[CDATA\[.*?\]\]>)/s';

    // Because GitHub links nothing in a code span or an HTML comment, both are blanked, keeping the line breaks so every line keeps its number.
    /**
     * @param array<int, string> $paragraph
     *
     * @return array<int, array{string, list<string>}>
     */
    public function of(array $paragraph): array
    {
        $text = implode("\n", $paragraph);
        $visible = '';
        $comments = [];
        $position = 0;

        while ($position < strlen($text)) {
            [$part, $next, $comment] = $this->nextPart($text, $position);

            if (null !== $comment) {
                $comments[substr_count($visible, "\n")][] = $comment;
            }

            $visible .= $part;
            $position = $next;
        }

        return $this->byLine(array_keys($paragraph), explode("\n", $visible), $comments);
    }

    /**
     * @return array{string, int, ?string}
     */
    private function nextPart(string $text, int $position): array
    {
        // Because CommonMark reads a backslash-escaped backtick or "<" as text, it opens neither a code span nor a comment.
        if ('\\' === $text[$position]) {
            return [substr($text, $position, 2), $position + 2, null];
        }

        if ('`' === $text[$position]) {
            return $this->codeSpanAt($text, $position);
        }

        if (0 === substr_compare($text, self::COMMENT_OPENING, $position, strlen(self::COMMENT_OPENING))) {
            return $this->commentAt($text, $position);
        }

        // Because CommonMark reads an autolink or raw HTML (a tag, a processing instruction, a declaration, a CDATA section) before a code span that opens inside it, a backtick there is text and its contents stay visible.
        if ('<' === $text[$position] && 1 === preg_match(self::AUTOLINK_OR_TAG, $text, $match, 0, $position)) {
            return [$match[0], $position + strlen($match[0]), null];
        }

        // Because only a backslash, a backtick or "<" can start something else, plain text is taken in one run up to the next of them.
        $run = max(1, strcspn($text, '\\`<', $position));

        return [substr($text, $position, $run), $position + $run, null];
    }

    /**
     * @return array{string, int, null}
     */
    private function codeSpanAt(string $text, int $position): array
    {
        $run = strspn($text, '`', $position);
        $found = preg_match('/(?<!`)`{'.$run.'}(?!`)/', $text, $match, PREG_OFFSET_CAPTURE, $position + $run);

        if (1 !== $found) {
            return [str_repeat('`', $run), $position + $run, null];
        }

        $end = $match[0][1] + $run;

        return [$this->blanked(substr($text, $position, $end - $position)), $end, null];
    }

    /**
     * @return array{string, int, ?string}
     */
    private function commentAt(string $text, int $position): array
    {
        // Because CommonMark closes "<!-->" and "<!--->" at once, the closing is searched from the opener's own dashes.
        $closing = strpos($text, self::COMMENT_CLOSING, $position + strlen(self::COMMENT_OPENING) - 2);

        if (false === $closing) {
            return ['<', $position + 1, null];
        }

        $comment = substr($text, $position, $closing + strlen(self::COMMENT_CLOSING) - $position);

        return [$this->blanked($comment), $position + strlen($comment), $comment];
    }

    // Because a failed pattern would blank the whole text, blanking uses no pattern.
    private function blanked(string $text): string
    {
        return implode("\n", array_map(static fn (string $line): string => str_repeat(' ', strlen($line)), explode("\n", $text)));
    }

    /**
     * @param list<int>                $numbers
     * @param list<string>             $lines
     * @param array<int, list<string>> $comments
     *
     * @return array<int, array{string, list<string>}>
     */
    private function byLine(array $numbers, array $lines, array $comments): array
    {
        $byLine = [];

        foreach ($numbers as $row => $number) {
            $byLine[$number] = [$lines[$row] ?? '', $comments[$row] ?? []];
        }

        return $byLine;
    }
}
