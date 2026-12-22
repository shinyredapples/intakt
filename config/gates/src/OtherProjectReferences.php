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

    public const string AFTER_AN_ADDRESS = 'a reference right after an address';

    // Because no place to end an address both keeps a neighbor scanned and keeps every query value unread, a reference in the same run of characters as an earlier address start is reported without its text.
    private const string ADDRESS_BEFORE = '~(?:https?://|www\.|github\.com/)[^\s<]*\z~i';

    // Because a query value or a link destination without a scheme is no reference of its own either, a reference after a "?", "=", "&" or a "](" with text after it in the same run is reported without its text too.
    private const string QUERY_BEFORE = '~(?:[?=&]|\]\(.)[^\s<]*\z~';
    private const string OPEN_ADDRESS = 'www.';

    // Because the rest of an address, a query string too, is consumed unreported, it ends at a table cell's "|" and at a ")" or "]" that closes a Markdown link or that no address text follows, so an adjacent address or the next cell is still scanned.
    private const string ADDRESS_REST = '(?(DEFINE)(?<rest>(?>[^\s<>()\[\]|]++|\((?&rest)\)?|\[(?&rest)\]?)*)'
        .'(?<bare>(?>[^\s<>()\[\]|]++|\((?&bare)\)?|\[(?&bare)\]?|[)\]](?=[^\s<>()\[\]|]))*))';

    /**
     * @return list<array{int, ?string}>
     */
    public function in(string $text): array
    {
        $references = [];
        $openAddresses = [];
        $prose = new MarkdownProse(new MarkdownCodeBlocks(new FencedCodeBlocks(), new MarkdownListIndents()), new MarkdownQuotes());

        foreach ($prose->paragraphs($text) as $paragraph) {
            [$found, $openAddresses] = $this->inParagraph($paragraph, $openAddresses);
            $references = [...$references, ...$found];
        }

        return $references;
    }

    public function message(?string $reference): string
    {
        return match ($reference) {
            null => 'could not read it for references to another project; shorten or simplify the line',
            self::AFTER_AN_ADDRESS => $reference.' may link another project; put the address in backticks or add <!-- upstream-link: <reason> --> on its line',
            default => $reference.' links another project; put it in backticks or add <!-- upstream-link: <reason> --> on its line',
        };
    }

    // Because a line with a "|" is read cell by cell while GitHub may read it as one address, an address a cell leaves open stays open in the next cell of that line.
    /**
     * @param array<int, string> $paragraph
     * @param array<int, string> $openAddresses
     *
     * @return array{list<array{int, ?string}>, array<int, string>}
     */
    private function inParagraph(array $paragraph, array $openAddresses): array
    {
        $references = [];

        foreach (new MarkdownVisibleText()->of($paragraph) as $number => [$line, $comments]) {
            $written = $paragraph[$number] ?? '';
            $before = $this->runBefore($written, $line, $openAddresses[$number] ?? '');

            foreach ($this->optedIn($comments) ? [] : $this->referencesOn($line, $before, $written) as $reference) {
                $references[] = [$number, $reference];
            }

            $openAddresses[$number] = $this->leavesARunOpen($before, $written) ? self::OPEN_ADDRESS : '';
        }

        return [$references, $openAddresses];
    }

    // Because a code span or comment blanked inside an address would split its run, the run is read on the line as written; blanking keeps the length, and a line that does not line up is null: one run.
    private function runBefore(string $written, string $visible, string $open): ?string
    {
        return strlen($written) === strlen($visible) ? $open : null;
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
    private function referencesOn(string $line, ?string $before, string $written): array
    {
        $pattern = '~(?<![A-Za-z0-9./@-])(?<shortOwner>'.self::OWNER.')/(?<shortRepository>'.self::REPOSITORY.')(?<shortId>#\d+|@[0-9a-f]{7,40})(?![A-Za-z0-9])'
            .'|(?<![A-Za-z0-9.-])(?<urlInLink>(?<=\]\())?(?:https?://)?(?:www\.)?github\.com/(?<urlOwner>'.self::OWNER.')/(?<urlRepository>'.self::REPOSITORY.')/'
            .'(?:(?<kind>issues|pull)/(?<number>\d+)|commit/(?<sha>[0-9a-f]{7,40}))(?(urlInLink)(?&rest)|(?&bare))'
            .'|(?<![A-Za-z0-9.-])(?<inLink>(?<=\]\())?(?:https?://|www\.)(?(inLink)(?&rest)|(?&bare))'.self::ADDRESS_REST.'~i';
        if (false === preg_match_all($pattern, $line, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL | PREG_OFFSET_CAPTURE) || PREG_NO_ERROR !== preg_last_error()) {
            return [null];
        }

        $references = [];

        foreach ($matches as $match) {
            $references[] = $this->reported(array_map(static fn (array $group): ?string => $group[0], $match), null === $before ? null : $before.substr($written, 0, $match[0][1]));
        }

        return array_values(array_filter($references, static fn (?string $reference): bool => null !== $reference));
    }

    private function leavesARunOpen(?string $before, string $written): bool
    {
        return null === $before || $this->sharesARun($before.$written);
    }

    /**
     * @param array<array-key, ?string> $match
     */
    private function reported(array $match, ?string $before): ?string
    {
        if (null === ($match['shortOwner'] ?? $match['urlOwner'])) {
            return null;
        }

        $repository = ($match['shortOwner'] ?? $match['urlOwner']).'/'.($match['shortRepository'] ?? $match['urlRepository']);

        if (self::THIS_REPOSITORY === strtolower($repository)) {
            return null;
        }

        if (null === $before || $this->sharesARun($before)) {
            return self::AFTER_AN_ADDRESS;
        }

        if (null !== $match['shortId']) {
            return $repository.$match['shortId'];
        }

        return 'github.com/'.$repository.'/'.(null !== $match['number'] ? $match['kind'].'/'.$match['number'] : 'commit/'.$match['sha']);
    }

    // Because a text the pattern cannot read may end in an address or a query, a failed match counts as one.
    private function sharesARun(string $text): bool
    {
        return 0 !== preg_match(self::ADDRESS_BEFORE, $text) || 0 !== preg_match(self::QUERY_BEFORE, $text);
    }
}
