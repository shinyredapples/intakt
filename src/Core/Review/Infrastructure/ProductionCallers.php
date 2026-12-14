<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Any mention, in any letter case, in a hunk that adds code outside tests and docs counts as a caller, except the declaration and comments, because a call written in another form, or an added receiver whose call sits on a context line, must end the exception rather than keep it.
final readonly class ProductionCallers
{
    // At the repository root only, and Test.php only as the file name's own case-sensitive end, because src/Latest.php or src/Cart/docs/ is production code.
    private const string TEST_OR_DOCS = '~^(?:tests|docs)/|Test\.php$|\.md$~';
    private const string PHP = '~\.php$~';
    private const string DECLARATION = '/\b(?:function|class|interface|trait|enum|const|case)\s+(?:\w+\s+)?&?%s(?!\w)/i';
    private const string WORD = '/(?<![\w$])%s(?!\w)/i';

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
        $codeOf = null !== $path && 1 === preg_match(self::PHP, $path) ? $this->phpCodeOf(...) : $this->textOf(...);

        return array_any(array_slice(false === $hunks ? [] : $hunks, 1), function (string $hunk) use ($codeOf, $quoted): bool {
            [$code, $addsCode] = $codeOf($hunk);

            return $addsCode && $this->mentions($code, $quoted);
        });
    }

    // The hunk's new side read by PHP's tokenizer as a whole, so a docblock line, a "*" that continues a multiplication and a comment marker inside a string are told apart by their context; the hunk adds code when a token that is no closed comment and no whitespace spans an added line.
    /**
     * @return array{string, bool}
     */
    private function phpCodeOf(string $hunk): array
    {
        [$source, $added] = $this->newSideOf($hunk);
        $code = '';
        $addsCode = false;
        $at = 1;

        foreach (token_get_all("<?php\n".implode("\n", $source)) as $token) {
            [$text, $at] = is_array($token) ? [$token[1], $token[2]] : [$token, $at];
            $comment = $this->isClosedComment($token);
            $code .= $comment ? ' ' : $text;
            $addsCode = $addsCode || (!$comment && '' !== trim($text) && $this->spansAddedLine($added, $at, $at + substr_count($text, "\n")));
            $at += substr_count($text, "\n");
        }

        return [$code, $addsCode];
    }

    // Every line of a file that is not PHP is code, because PHP's comment markers mean nothing there ("{# sum #} {{ cart.total }}" in a template).
    /**
     * @return array{string, bool}
     */
    private function textOf(string $hunk): array
    {
        [$source, $added] = $this->newSideOf($hunk);
        $addsText = array_any(array_keys(array_filter($added)), static fn (int $line): bool => '' !== trim($source[$line - 2]));

        return [implode("\n", $source), $addsText];
    }

    // The declaration is no caller of itself, so it is taken out before the name is searched; over the hunk's whole new side, so a declaration across lines is seen as one.
    private function mentions(string $code, string $quoted): bool
    {
        $withoutDeclaration = (string) preg_replace(sprintf(self::DECLARATION, $quoted), '', $code);

        return 1 === preg_match(sprintf(self::WORD, $quoted), $withoutDeclaration);
    }

    // Keyed by the tokenizer's line number, because the opening tag the tokenizer needs takes line 1.
    /**
     * @return array{list<string>, array<int, bool>}
     */
    private function newSideOf(string $hunk): array
    {
        $source = [];
        $added = [];

        foreach (array_slice(explode("\n", $hunk), 1) as $line) {
            if (str_starts_with($line, '+') || str_starts_with($line, ' ')) {
                $source[] = substr($line, 1);
                $added[count($source) + 1] = str_starts_with($line, '+');
            }
        }

        return [$source, $added];
    }

    // A block comment the hunk leaves open counts as code, because the hunk may end before the comment does and a caller after it must not be hidden.
    /**
     * @param array{int, string, int}|string $token
     */
    private function isClosedComment(array|string $token): bool
    {
        if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            return false;
        }

        return !str_starts_with($token[1], '/*') || str_ends_with($token[1], '*/');
    }

    /**
     * @param array<int, bool> $added
     */
    private function spansAddedLine(array $added, int $from, int $to): bool
    {
        return array_any(range($from, $to), static fn (int $line): bool => $added[$line] ?? false);
    }
}
