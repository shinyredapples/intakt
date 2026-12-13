<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Any mention the diff adds outside tests, docs, comments and the declaration counts as a caller, because a call written in another form must end the exception rather than keep it.
final readonly class ProductionCallers
{
    private const string TEST_OR_DOCS = '~(?:^|/)(?:tests|docs)/|Test\.php$|\.md$~i';
    private const string DOC_LINE = '~^\s*\*.*$~';
    private const string DECLARATION = '/\b(?:function|class|interface|trait|enum|const|case)\s+(?:\w+\s+)?&?%s(?!\w)/i';
    private const string WORD = '/(?<![\w$])%s(?!\w)/';

    public function __construct(
        private DiffPaths $paths = new DiffPaths(),
    ) {
    }

    public function addedFor(string $diff, string $name): bool
    {
        $quoted = preg_quote($name, '/');
        $declaration = sprintf(self::DECLARATION, $quoted);
        $word = sprintf(self::WORD, $quoted);

        return array_any($this->productionLinesAddedIn($diff), fn (string $line): bool => 1 === preg_match($word, (string) preg_replace($declaration, '', $this->withoutComments((string) preg_replace(self::DOC_LINE, '', $line)))));
    }

    // PHP's own tokenizer and not a pattern, because a comment marker inside a string such as sprintf('#%d', $cart->total()) starts no comment; a quote or comment the line leaves open keeps what the tokenizer reads as code or string, so an unclear line counts as a caller.
    private function withoutComments(string $line): string
    {
        $tokens = array_slice(token_get_all('<?php '.$line), 1);
        $code = array_filter($tokens, static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true));

        return implode('', array_map(static fn (array|string $token): string => is_array($token) ? $token[1] : $token, $code));
    }

    // Lines of files outside tests and docs, because a caller there is no production caller; a file whose path the diff does not name counts, so an unreadable header never keeps the exception alive.
    /**
     * @return list<string>
     */
    private function productionLinesAddedIn(string $diff): array
    {
        $files = preg_split('~^(?=diff --git )~m', $diff);
        $lines = [];

        foreach (false === $files ? [] : $files as $file) {
            $path = array_last($this->paths->in($file));
            $lines = [...$lines, ...(null !== $path && 1 === preg_match(self::TEST_OR_DOCS, $path) ? [] : $this->addedLinesOf($file))];
        }

        return $lines;
    }

    // Only lines after the first hunk header, because the file header's "+++" line is no added line.
    /**
     * @return list<string>
     */
    private function addedLinesOf(string $file): array
    {
        $hunks = preg_split('~^(?=@@)~m', $file, 2);
        $body = false === $hunks || !isset($hunks[1]) ? '' : $hunks[1];
        $added = array_filter(explode("\n", $body), static fn (string $line): bool => str_starts_with($line, '+'));

        return array_values(array_map(static fn (string $line): string => substr($line, 1), $added));
    }
}
