<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The brackets that may still open a link, because GitHub reads a target only after the text of one (https://spec.commonmark.org/0.31.2/#links).
#[Exclude]
final class OpenBrackets
{
    private const string LINK = '[';

    /** @var list<string> */
    private array $openers = [];
    private bool $isAroundALink = false;

    public function areOpen(): bool
    {
        return [] !== $this->openers;
    }

    public function targetAfter(InlinePart $bracket, string $text): string
    {
        if (']' !== $bracket->text) {
            $this->openers[] = $bracket->text;
            // Any further "[" lets those around a link open one again, unlike CommonMark, because GitHub's parser keeps one mark for all of them (https://github.com/github/cmark-gfm/blob/master/src/inlines.c, no_link_openers).
            $this->isAroundALink = $this->isAroundALink && self::LINK !== $bracket->text;

            return '';
        }

        $opener = array_pop($this->openers);

        if (null === $opener || (self::LINK === $opener && $this->isAroundALink)) {
            return '';
        }

        $target = LinkTarget::startingAt($bracket->end(), $text);
        $this->isAroundALink = $this->isAroundALink || ('' !== $target && self::LINK === $opener);

        return $target;
    }
}
