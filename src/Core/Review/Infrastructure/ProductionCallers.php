<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Any mention the diff adds outside tests, docs, comments and the declaration counts as a caller, because a call written in another form must end the exception rather than keep it.
final readonly class ProductionCallers
{
    private const string TEST_OR_DOCS = '~(?:^|/)(?:tests|docs)/|Test\.php$|\.md$~i';
    private const string DECLARATION = '/\b(?:function|class|interface|trait|enum|const|case)\s+(?:\w+\s+)?&?%s(?!\w)/i';
    private const string WORD = '/(?<![\w$])%s(?!\w)/';

    public function __construct(
        private DiffPaths $paths = new DiffPaths(),
    ) {
    }

    public function addedFor(string $diff, string $name): bool
    {
        $quoted = preg_quote($name, '/');

        return array_any($this->productionCodeAddedIn($diff), fn (string $code): bool => $this->mentions($code, $quoted));
    }

    // Lines of files outside tests and docs, because a caller there is no production caller; a file whose path the diff does not name counts, so an unreadable header never keeps the exception alive.
    /**
     * @return list<string>
     */
    private function productionCodeAddedIn(string $diff): array
    {
        $files = preg_split('~^(?=diff --git )~m', $diff);
        $code = [];

        foreach (false === $files ? [] : $files as $file) {
            $path = array_last($this->paths->in($file));
            $code = [...$code, ...(null !== $path && 1 === preg_match(self::TEST_OR_DOCS, $path) ? [] : $this->addedCodeOf($file))];
        }

        return $code;
    }

    // The declaration is no caller of itself, so it is taken out before the name is searched.
    private function mentions(string $code, string $quoted): bool
    {
        $withoutDeclaration = (string) preg_replace(sprintf(self::DECLARATION, $quoted), '', $code);

        return 1 === preg_match(sprintf(self::WORD, $quoted), $withoutDeclaration);
    }

    // Each hunk after the file header, because the header's "+++" line is no added line.
    /**
     * @return list<string>
     */
    private function addedCodeOf(string $file): array
    {
        $hunks = preg_split('~^(?=@@)~m', $file);
        $code = [];

        foreach (array_slice(false === $hunks ? [] : $hunks, 1) as $hunk) {
            $code = [...$code, ...$this->codeOfAddedLines($hunk)];
        }

        return $code;
    }

    // The hunk's new side read by PHP's tokenizer as a whole, so a docblock line, a "*" that continues a multiplication and a comment marker inside a string are told apart by their context; a token that spans an added line counts for it, so code on an added line is never lost.
    /**
     * @return list<string>
     */
    private function codeOfAddedLines(string $hunk): array
    {
        [$source, $added] = $this->newSideOf($hunk);
        $code = [];
        $at = 1;

        foreach (token_get_all("<?php\n".implode("\n", $source)) as $token) {
            [$text, $at] = is_array($token) ? [$token[1], $token[2]] : [$token, $at];
            $line = $this->isClosedComment($token) ? null : $this->firstAddedLine($added, $at, $at + substr_count($text, "\n"));

            if (null !== $line) {
                $code[$line] = ($code[$line] ?? '').$text;
            }

            $at += substr_count($text, "\n");
        }

        return array_values($code);
    }

    // Context and added lines in order, and which of them were added, by the tokenizer's line number (the opening tag takes line 1).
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

    /**
     * @param array<int, bool> $added
     */
    private function firstAddedLine(array $added, int $from, int $to): ?int
    {
        return array_find(range($from, $to), static fn (int $line): bool => $added[$line] ?? false);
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
}
