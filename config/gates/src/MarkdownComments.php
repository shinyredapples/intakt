<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownComments
{
    // Because in CommonMark a line opening with "<!--" starts an HTML block that runs to the line holding "-->", the lines between are hidden.
    private const string BLOCK_START = '/^ {0,3}<!--/';

    private const string CLOSED_COMMENT = '/<!--.*?-->/';

    private const string END = '-->';

    /** @var array<int, string> */
    private array $visible;

    /** @var array<int, true> */
    private array $hidden;

    /**
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     */
    public function __construct(array $contents, array $kinds)
    {
        $visible = [];
        $hidden = [];
        $open = false;

        foreach ($contents as $index => $text) {
            if ($open) {
                $hidden[$index] = true;
                $rest = $this->afterEnd($text);
                $open = null === $rest;
                $visible[$index] = $this->withoutClosed($rest ?? '');

                continue;
            }

            $text = MarkdownLineKind::Code === $kinds[$index] ? '' : $this->withoutClosed($text);
            $open = 1 === preg_match(self::BLOCK_START, $text);
            $visible[$index] = $open ? '' : $text;
        }

        $this->visible = $visible;
        $this->hidden = $hidden;
    }

    public function visible(int $index): string
    {
        return $this->visible[$index] ?? '';
    }

    public function hides(int $index): bool
    {
        return isset($this->hidden[$index]);
    }

    private function afterEnd(string $text): ?string
    {
        $end = strpos($text, self::END);

        return false === $end ? null : substr($text, $end + strlen(self::END));
    }

    private function withoutClosed(string $text): string
    {
        return preg_replace(self::CLOSED_COMMENT, '', $text) ?? $text;
    }
}
