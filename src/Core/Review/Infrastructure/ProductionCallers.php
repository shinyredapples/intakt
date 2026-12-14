<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Any mention, in any letter case, in a hunk that adds code outside tests and docs counts as a caller, except the declaration and comments, because a call written in another form, or an added receiver whose call sits on a context line, must end the exception rather than keep it; so does a mention a hunk's deletions take out of a comment, since deleting "/*" and "*/" makes a call live without adding a line.
final readonly class ProductionCallers
{
    // At the repository root only, and Test.php only as the file name's own case-sensitive end, because src/Latest.php or src/Cart/docs/ is production code.
    private const string TEST_OR_DOCS = '~^(?:tests|docs)/|Test\.php$|\.md$~';
    private const string PHP = '~\.php$~';
    private const string DECLARATION = '/\b(?:function|class|interface|trait|enum|const|case)\s+(?:\w+\s+)?&?%s(?!\w)/i';
    private const string WORD = '/(?<![\w$])%s(?!\w)/i';
    private const string ADDED = '+';
    private const string DELETED = '-';

    public function __construct(
        private DiffPaths $paths = new DiffPaths(),
    ) {
    }

    // A file whose path the diff does not name counts, so an unreadable header never keeps the exception alive.
    public function addedFor(string $diff, string $name): bool
    {
        $quoted = preg_quote($name, '/');
        $files = preg_split('~^(?=diff --git )~m', $diff);

        return array_any(false === $files ? [] : $files, function (string $file) use ($quoted): bool {
            $path = array_last($this->paths->in($file));

            return (null === $path || 1 !== preg_match(self::TEST_OR_DOCS, $path)) && $this->callsIn($file, $path, $quoted);
        });
    }

    // Each hunk after the file header, because the header's "+++" line is no added line; PHP's tokenizer only for a .php file.
    private function callsIn(string $file, ?string $path, string $quoted): bool
    {
        $hunks = preg_split('~^(?=@@)~m', $file);
        $hunks = array_slice(false === $hunks ? [] : $hunks, 1);

        if (null === $path || 1 !== preg_match(self::PHP, $path)) {
            return array_any($hunks, fn (string $hunk): bool => $this->textCallsIn($hunk, $quoted));
        }

        return array_any($hunks, fn (string $hunk): bool => $this->phpCallsIn($hunk, $quoted)) || $this->uncommentsMention($hunks, $quoted);
    }

    // Every line of a file that is not PHP is code, because PHP's comment markers mean nothing there ("{# sum #} {{ cart.total }}" in a template).
    private function textCallsIn(string $hunk, string $quoted): bool
    {
        [$source, $added] = $this->sideOf($hunk, self::ADDED);
        $addsText = array_any(array_keys(array_filter($added)), static fn (int $line): bool => '' !== trim($source[$line - 2]));

        return $addsText && $this->mentions(implode("\n", $source), $quoted);
    }

    private function phpCallsIn(string $hunk, string $quoted): bool
    {
        [$code, $addsCode] = $this->phpCodeOf($this->sideOf($hunk, self::ADDED));

        return $addsCode && $this->mentions($code, $quoted);
    }

    // Keyed by the tokenizer's line number, because the opening tag the tokenizer needs takes line 1.
    /**
     * @return array{list<string>, array<int, bool>}
     */
    private function sideOf(string $hunk, string $marker): array
    {
        $source = [];
        $changed = [];

        foreach (array_slice(explode("\n", $hunk), 1) as $line) {
            if (str_starts_with($line, $marker) || str_starts_with($line, ' ')) {
                $source[] = substr($line, 1);
                $changed[count($source) + 1] = str_starts_with($line, $marker);
            }
        }

        return [$source, $changed];
    }

    // The hunk's side read by PHP's tokenizer as a whole, so a docblock line, a "*" that continues a multiplication and a comment marker inside a string are told apart by their context; the side holds changed code when a token that is no closed comment and no whitespace spans a changed line. A comment is blanked byte for byte, so a context line keeps its columns on both sides.
    /**
     * @param array{list<string>, array<int, bool>} $side
     *
     * @return array{string, bool}
     */
    private function phpCodeOf(array $side): array
    {
        [$source, $changed] = $side;
        $code = '';
        $changesCode = false;
        $at = 1;

        foreach (token_get_all("<?php\n".implode("\n", $source)) as $token) {
            [$text, $at] = is_array($token) ? [$token[1], $token[2]] : [$token, $at];
            $comment = $this->isClosedComment($token);
            $code .= $comment ? $this->blanked($text) : $text;
            $changesCode = $changesCode || (!$comment && '' !== trim($text) && $this->spansChangedLine($changed, $at, $at + substr_count($text, "\n")));
            $at += substr_count($text, "\n");
        }

        return [$code, $changesCode];
    }

    private function mentions(string $code, string $quoted): bool
    {
        return 1 === preg_match(sprintf(self::WORD, $quoted), $this->withoutDeclaration($code, $quoted));
    }

    // A context line holds the same bytes on both sides, so a mention that is code on its new side where its old side held a comment was uncovered by the deletions; a mention that was code before is no new caller. Git splits a long comment's deleted delimiters into two hunks, so a side that ends inside a block comment starts the file's next hunk inside it too; the lines between the hunks are not in the diff, so a mention there cannot be seen.
    /**
     * @param list<string> $hunks
     */
    private function uncommentsMention(array $hunks, string $quoted): bool
    {
        $oldCarry = [];
        $newCarry = [];

        foreach ($hunks as $hunk) {
            [$oldLines, $oldCarry] = $this->commentFreeLinesOf($this->sideOf($hunk, self::DELETED)[0], $oldCarry, $quoted);
            [$newLines, $newCarry] = $this->commentFreeLinesOf($this->sideOf($hunk, self::ADDED)[0], $newCarry, $quoted);
            $deletes = 1 === preg_match('~^-~m', $hunk);

            if ($deletes && array_any($this->contextLinesOf($hunk), fn (int $old, int $new): bool => $this->uncovered($newLines[$new - 1] ?? '', $oldLines[$old - 1] ?? '', $quoted))) {
                return true;
            }
        }

        return false;
    }

    // Every comment blanked, an open one too, on both sides alike, so a mention the old side hid in a comment that runs past the hunk is told apart from one the new side still hides. The carry reopens the previous hunk's open comment on a line of its own that is dropped again, so the lines keep their numbers; it is returned for the next hunk.
    /**
     * @param list<string> $source
     * @param list<string> $carry
     *
     * @return array{list<string>, list<string>}
     */
    private function commentFreeLinesOf(array $source, array $carry, string $quoted): array
    {
        $tokens = token_get_all("<?php\n".implode("\n", [...$carry, ...$source]));
        $code = implode('', array_map(fn (array|string $token): string => is_array($token) ? ($this->isComment($token) ? $this->blanked($token[1]) : $token[1]) : $token, $tokens));
        $lines = explode("\n", $this->withoutDeclaration($code, $quoted));
        array_splice($lines, 1, count($carry));
        $last = array_last($tokens);

        return [$lines, null !== $last && $this->isComment($last) && !$this->isClosedComment($last) ? ['/*'] : []];
    }

    /**
     * @param array{int, string, int}|string $token
     */
    private function isComment(array|string $token): bool
    {
        return is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true);
    }

    // A block comment the hunk leaves open counts as code, because the hunk may end before the comment does and a caller after it must not be hidden.
    /**
     * @param array{int, string, int}|string $token
     */
    private function isClosedComment(array|string $token): bool
    {
        if (!$this->isComment($token)) {
            return false;
        }

        return !is_array($token) || !str_starts_with($token[1], '/*') || str_ends_with($token[1], '*/');
    }

    private function blanked(string $text): string
    {
        return (string) preg_replace('/[^\n]/', ' ', $text);
    }

    /**
     * @param array<int, bool> $changed
     */
    private function spansChangedLine(array $changed, int $from, int $to): bool
    {
        return array_any(range($from, $to), static fn (int $line): bool => $changed[$line] ?? false);
    }

    // The declaration is no caller of itself, so it is blanked before the name is searched; over the side's whole code, so a declaration across lines is seen as one, and byte for byte, so the columns stay.
    private function withoutDeclaration(string $code, string $quoted): string
    {
        return (string) preg_replace_callback(sprintf(self::DECLARATION, $quoted), fn (array $declaration): string => $this->blanked($declaration[0]), $code);
    }

    // Keyed by the new side's tokenizer line number, because that is the line the mention is read on; the value is the same line's number on the old side.
    /**
     * @return array<int, int>
     */
    private function contextLinesOf(string $hunk): array
    {
        $pairs = [];
        $old = 1;
        $new = 1;

        foreach (array_slice(explode("\n", $hunk), 1) as $line) {
            $context = str_starts_with($line, ' ');
            $old += (int) ($context || str_starts_with($line, self::DELETED));
            $new += (int) ($context || str_starts_with($line, self::ADDED));
            if ($context) {
                $pairs[$new] = $old;
            }
        }

        return $pairs;
    }

    // Blank bytes on the old side at the mention's place mean a comment held it there, because a comment is blanked byte for byte.
    private function uncovered(string $newLine, string $oldLine, string $quoted): bool
    {
        preg_match_all(sprintf(self::WORD, $quoted), $newLine, $matches, PREG_OFFSET_CAPTURE);

        return array_any($matches[0], static fn (array $match): bool => '' === trim(substr($oldLine, $match[1], strlen($match[0]))));
    }
}
