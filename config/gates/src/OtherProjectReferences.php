<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class OtherProjectReferences
{
    // Because a local mirror clone has no GitHub remote to read the identity from, and composer.json names the same repository.
    private const string THIS_REPOSITORY = 'shinyredapples/intakt';
    private const string OWNER = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})';
    private const string REPOSITORY = '[A-Za-z0-9._-]+';
    private const string OPT_IN = '/\A<!--\s*upstream-link:\s*(?!-->)\S/';

    // Because the rest of an address, a query string too, is consumed unreported, it keeps its parentheses and brackets but ends at one that closes a Markdown link or at a table cell's "|", so an adjacent address or the next cell is still scanned.
    // Because GitHub ends a bare address only at white space, its rest goes on past a ")" or "]" that text follows, so a query value is never reported as a reference.
    private const string ADDRESS_REST = '(?(DEFINE)(?<rest>(?>[^\s<>()\[\]|]++|\((?&rest)\)?|\[(?&rest)\]?)*)'
        .'(?<bare>(?>[^\s<>()\[\]|]++|\((?&bare)\)?|\[(?&bare)\]?|[)\]](?=[^\s<>()\[\]|]))*))';

    /**
     * @return list<array{int, ?string}>
     */
    public function in(string $text): array
    {
        $references = [];
        $prose = new MarkdownProse(new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents()), new MarkdownQuotes());

        foreach ($prose->paragraphs($text) as $paragraph) {
            $references = [...$references, ...$this->inParagraph($paragraph)];
        }

        return $references;
    }

    /**
     * @param array<int, string> $paragraph
     *
     * @return list<array{int, ?string}>
     */
    private function inParagraph(array $paragraph): array
    {
        $references = [];

        foreach (new MarkdownVisibleText()->of($paragraph) as $number => [$line, $comments]) {
            foreach ($this->optedIn($comments) ? [] : $this->referencesOn($line) as $reference) {
                $references[] = [$number, $reference];
            }
        }

        return $references;
    }

    /**
     * @param list<string> $comments
     */
    private function optedIn(array $comments): bool
    {
        return array_any($comments, static fn (string $comment): bool => 1 === preg_match(self::OPT_IN, $comment));
    }

    // Because a finding leaves the machine, it names only the repository and number or hash; "_" emphasis still links, and an unread line is null.
    /**
     * @return list<?string>
     */
    private function referencesOn(string $line): array
    {
        $pattern = '~(?<![A-Za-z0-9./@-])(?<shortOwner>'.self::OWNER.')/(?<shortRepository>'.self::REPOSITORY.')(?<shortId>#\d+|@[0-9a-f]{7,40})(?![A-Za-z0-9])'
            .'|(?<![A-Za-z0-9.-])(?<urlInLink>(?<=\]\())?(?:https?://)?(?:www\.)?github\.com/(?<urlOwner>'.self::OWNER.')/(?<urlRepository>'.self::REPOSITORY.')/'
            .'(?:(?<kind>issues|pull)/(?<number>\d+)|commit/(?<sha>[0-9a-f]{7,40}))(?(urlInLink)(?&rest)|(?&bare))'
            .'|(?<![A-Za-z0-9.-])(?<inLink>(?<=\]\())?(?:https?://|www\.)(?(inLink)(?&rest)|(?&bare))'.self::ADDRESS_REST.'~i';
        if (false === preg_match_all($pattern, $line, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) || PREG_NO_ERROR !== preg_last_error()) {
            return [null];
        }

        return array_values(array_filter(array_map($this->reported(...), $matches), static fn (?string $reference): bool => null !== $reference));
    }

    /**
     * @param array<array-key, ?string> $match
     */
    private function reported(array $match): ?string
    {
        if (null === ($match['shortOwner'] ?? $match['urlOwner'])) {
            return null;
        }

        $repository = ($match['shortOwner'] ?? $match['urlOwner']).'/'.($match['shortRepository'] ?? $match['urlRepository']);

        if (self::THIS_REPOSITORY === strtolower($repository)) {
            return null;
        }

        if (null !== $match['shortId']) {
            return $repository.$match['shortId'];
        }

        return 'github.com/'.$repository.'/'.(null !== $match['number'] ? $match['kind'].'/'.$match['number'] : 'commit/'.$match['sha']);
    }
}
