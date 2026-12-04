<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownComments
{
    // Because in CommonMark a "<!--" left open hides the lines up to the one holding "-->", whether it starts an HTML block or sits inline after prose or a list marker.
    private const string START = '<!--';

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
            $start = strpos($text, self::START);
            $open = false !== $start;
            $visible[$index] = false === $start ? $text : substr($text, 0, $start);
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
