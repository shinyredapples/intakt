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

    // The file is named by Intakt, never by the text, so the note outside the fence holds no untrusted byte.
    public function fencedWithCopyIn(UntrustedSource $source, string $text, string $file): FencedText
    {
        if (!$this->cuts($text)) {
            return $this->fenced($source, $text);
        }
        $head = $this->head($text);

        return $this->fence->wrap($source, $head)->cutWithCopyIn(strlen($head), strlen($text), $file);
    }

    public function cuts(string $text): bool
    {
        return strlen($text) > self::CEILING_BYTES;
    }

    // Cutting by bytes at a character boundary, so a multibyte character is never split.
    private function head(string $text): string
    {
        return mb_strcut($text, 0, self::CEILING_BYTES, 'UTF-8');
    }
}
