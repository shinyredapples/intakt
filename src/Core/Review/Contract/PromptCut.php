<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A constant, not an option: no caller needs another ceiling, and a fixed one keeps the cached prompt prefix and the tests stable. In the contract, because the builder prompt cuts its inputs with the same rule.
final readonly class PromptCut
{
    public const int CEILING_BYTES = 100_000;

    public function __construct(private Fence $fence)
    {
    }

    public function fenced(UntrustedSource $source, string $text): FencedText
    {
        $fenced = $text
            |> $this->head(...)
            |> (fn (string $head): FencedText => $this->fence->wrap($source, $head));

        return $this->cuts($text) ? $fenced->cut(strlen($this->head($text)), strlen($text)) : $fenced;
    }

    // For a reader that can read a whole file, so the note names the file that holds the rest instead of leaving it out.
    public function fencedWithRestIn(UntrustedSource $source, string $text, string $file): FencedText
    {
        $fenced = $this->fence->wrap($source, $this->head($text));
        // Counted as the job's Read tool counts them (split at each line feed), so a read with this limit covers the file whole.
        $fileLines = substr_count($this->fencedRestOf($source, $text), "\n") + 1;

        return $this->cuts($text) ? $fenced->restIn(strlen($this->head($text)), strlen($text), $file, $fileLines) : $fenced;
    }

    // The file a reader with a file tool gets: in a fence of its own like the part the prompt shows, because it reaches the model as the same untrusted text; empty for a text that is not cut.
    public function fencedRestOf(UntrustedSource $source, string $text): string
    {
        $rest = $this->rest($text);

        return '' === $rest ? '' : $this->fence->wrap($source, $rest)->rendered();
    }

    public function cuts(string $text): bool
    {
        return strlen($text) > self::CEILING_BYTES;
    }

    // The exact bytes after the cut point, so the head the prompt shows and this rest together are the whole text; empty for a text that is not cut.
    public function rest(string $text): string
    {
        return substr($text, strlen($this->head($text)));
    }

    // Cutting by bytes at a character boundary, so a multibyte character is never split.
    private function head(string $text): string
    {
        return mb_strcut($text, 0, self::CEILING_BYTES, 'UTF-8');
    }
}
