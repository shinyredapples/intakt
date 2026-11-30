<?php

declare(strict_types=1);

namespace Intakt\Gates;

use Closure;

// Because CI reads the bytes a checkout writes, not the staged blob, and the gate must not run git's filters to get them.
final readonly class GitignoreCheckout
{
    // Because check-attr prints no value holding a space, this marker never equals a real value.
    private const string AMBIGUOUS = 'switch or string';

    // Because a string `ident=set` expands nothing and a string `text` or `crlf` of "set" or "unset" decides no line ends, yet check-attr prints each like the switch whose checkout differs; and the string `working-tree-encoding=unspecified` names an unknown charset, yet check-attr prints it like an absent attribute.
    private const array STRING_LOOKALIKES = ['working-tree-encoding' => ['unspecified'], 'ident' => ['set'], 'text' => ['set', 'unset'], 'crlf' => ['set', 'unset']];

    /**
     * @param array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}> $attributes
     */
    public function hasStringLookalikes(array $attributes): bool
    {
        return array_any($attributes, fn (array $values): bool => [] !== $this->lookalikesOf($values));
    }

    /**
     * @param array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}> $attributes
     * @param list<Closure(): string>                                                                                     $attributeSources
     *
     * @return array<string, array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string}>
     */
    public function withAmbiguousValues(array $attributes, array $attributeSources): array
    {
        // Because check-attr prints `ident` and the string `ident=set` both as "set", and `-text` and `text=unset` both as "unset", yet checkout expands only for the switch and converts line ends for the string, a printed value whose assignment as a string stands anywhere on a staged .gitattributes line counts as ambiguous. No boundary is asked for before or after it, since git has several (a blank, the closing quote of a pattern, a NUL) and a false hit only fails closed; only a line whose first non-blank character is `#` is left out, since git skips it.
        $needed = [];

        // Keyed by the whole assignment and not by the attribute name, because two files can need the two words of one attribute (`text=set` and `text=unset`); a set, because a list would grow with every rule file.
        foreach ($attributes as $values) {
            foreach ($this->printedLookalikes($values) as $assignment) {
                $needed[$assignment] = true;
            }
        }

        $found = [];

        // Because the attributes files of a large repository must not be held in memory together, each is read only when its turn comes, and none after the last needed assignment is found.
        foreach ($attributeSources as $source) {
            if (count($found) === count($needed)) {
                break;
            }

            $found = [...$found, ...$this->assignmentsIn($source(), array_values(array_diff(array_keys($needed), $found)))];
        }

        return array_map(
            fn (array $values): array => array_merge($values, array_fill_keys(array_keys(array_intersect($this->printedLookalikes($values), $found)), self::AMBIGUOUS)),
            $attributes,
        );
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    public function writesTheRawBlob(array $attributes): bool
    {
        // Because the raw blob is what CI reads only when checkout converts nothing that changes the rules: no charset and no ident expansion.
        return null === $this->convertingEncoding($attributes) && !in_array($attributes['ident'], ['set', self::AMBIGUOUS], true);
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    // Because checkout expands the ident keyword, then converts line ends, then the charset, the staged text goes through all three in that order; null when one cannot be reproduced, or when an ambiguous ident value would change the text.
    public function bytesOf(string $text, string $blob, array $attributes): ?string
    {
        $expanded = match ($attributes['ident']) {
            'set' => $this->identExpanded($text, $blob),
            self::AMBIGUOUS => $this->identExpanded($text, $blob) === $text ? $text : null,
            default => $text,
        };

        return null === $expanded ? null : $this->encoded($expanded, $attributes);
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $values
     *
     * @return array<string, list<string>>
     */
    private function lookalikesOf(array $values): array
    {
        return array_filter(self::STRING_LOOKALIKES, static fn (array $lookalikes, string $name): bool => in_array($values[$name], $lookalikes, true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $values
     *
     * @return array<string, string>
     */
    private function printedLookalikes(array $values): array
    {
        $names = array_keys($this->lookalikesOf($values));

        return array_combine($names, array_map(static fn (string $name): string => $name.'='.$values[$name], $names));
    }

    // Because a list of all lines of a large attributes file would not fit a modest memory limit, one line is held at a time.
    /**
     * @param list<string> $assignments
     *
     * @return list<string>
     */
    private function assignmentsIn(string $sources, array $assignments): array
    {
        $found = [];
        $offset = 0;

        while ($offset < strlen($sources) && count($found) < count($assignments)) {
            $end = strpos($sources, "\n", $offset);
            $end = false === $end ? strlen($sources) : $end;
            $line = ltrim(substr($sources, $offset, $end - $offset), " \t\r");
            $offset = $end + 1;

            if (!str_starts_with($line, '#')) {
                $found = [...$found, ...array_filter(array_diff($assignments, $found), static fn (string $assignment): bool => str_contains($line, $assignment))];
            }
        }

        return $found;
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    private function convertingEncoding(array $attributes): ?string
    {
        // Because git converts nothing for an unspecified or empty value or for UTF-8 under any spelling it matches (case ignored, dash optional), and keeps the bytes as they are; "set" and "unset" are no charset (git refuses the switch, and check-attr prints the string `=set` alike), so they are returned to fail as unknown.
        $value = $attributes['working-tree-encoding'];

        return in_array($value, ['unspecified', ''], true) || 1 === preg_match('/\Autf-?8\z/i', $value) ? null : $value;
    }

    // Because git's ident checkout writes each plain `$Id$` as `$Id: <blob id> $`, but scans other dollar forms (`$Id: ... $`, `$$Id$`) by rules this gate does not reproduce, a staged text holding any other `$` counts as differing (null); a text without `$Id` is left as it is, as git leaves it.
    private function identExpanded(string $text, string $blob): ?string
    {
        if (!str_contains($text, '$Id')) {
            return $text;
        }

        $parts = explode('$Id$', $text);

        return array_any($parts, static fn (string $part): bool => str_contains($part, '$')) ? null : implode('$Id: '.$blob.' $', $parts);
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    // Because git checks the UTF-8 blob out with iconv into the named charset, writing UTF-16LE-BOM (its own name, matched without case and with or without the dash) as a byte order mark and UTF-16LE, and leaves an empty blob as zero bytes; a switch value, an unknown charset (an ambiguous `unspecified` included), a character the charset cannot hold, or a value that is not plainly a name leaves the file differing (null), so nothing is ever judged by a guess: PHP's iconv reads a suffix such as //IGNORE as a mode and drops what the charset cannot hold, where git's conversion fails and the blob is written as it is. A text that does not end in an LF counts as differing too, because git does not flush the converter at the end, so a charset that holds a last character back for a possible combining mark (BIG5-HKSCS, TCVN) drops it, while PHP's iconv writes it; an LF after it always forces it out.
    private function encoded(string $blob, array $attributes): ?string
    {
        $encoding = $this->convertingEncoding($attributes);

        if (null === $encoding) {
            return $blob;
        }

        if (1 !== preg_match('/\A(?!(?:un)?set\z)[A-Za-z0-9._:-]+\z/', $encoding)) {
            return null;
        }

        if ('' === $blob) {
            return $blob;
        }

        [$charset, $mark] = 1 === preg_match('/\Autf-?16le-bom\z/i', $encoding) ? ['UTF-16LE', "\xFF\xFE"] : [$encoding, ''];
        $text = $this->lineEnded($blob, $attributes, $charset);

        if (null === $text || !str_ends_with($text, "\n")) {
            return null;
        }

        $encoded = $this->converted($text, $charset);

        return null === $encoded || !$this->isStateless($text, $charset) ? null : $mark.$encoded;
    }

    /**
     * @param array{working-tree-encoding: string, ident: string, text: string, eol: string, crlf: string} $attributes
     */
    // Because a CR that checkout writes before an LF becomes rule bytes once the charset encodes the line end as other bytes (IBM037's 0D 25), an encoded file's line ends are converted as git converts them: each LF without a CR before it becomes CR LF under `eol=crlf` unless `text`, or the legacy `crlf` that git asks when `text` decides nothing, marks the file binary; `auto` decides by content and an ambiguous value by an attribute line, which this gate does not reproduce (null); without `eol=crlf` the defaults leave LF as it is. A charset that writes CR LF as the bytes 0D 0A needs no decision, because the comparison folds that pair on both sides, so a CR inserted or not compares the same.
    private function lineEnded(string $text, array $attributes, string $charset): ?string
    {
        if ('crlf' !== $attributes['eol'] || "\r\n" === $this->converted("\r\n", $charset)) {
            return $text;
        }

        $action = $this->lineEndAction($attributes['text']);

        return match ('undefined' === $action ? $this->lineEndAction($attributes['crlf']) : $action) {
            'binary' => $text,
            'text', 'undefined' => preg_replace('/(?<!\r)\n/', "\r\n", $text),
            default => null,
        };
    }

    // Because git maps the switch and the string `input` to text, the unset switch to binary and any other string but `auto` to undefined; `auto` and an ambiguous value are unknown here.
    private function lineEndAction(string $value): string
    {
        return match ($value) {
            'set', 'input' => 'text',
            'unset' => 'binary',
            'auto', self::AMBIGUOUS => 'unknown',
            default => 'undefined',
        };
    }

    private function converted(string $text, string $charset): ?string
    {
        // Warnings silenced, because iconv reports an unknown charset or an unrepresentable character both as a warning and as false.
        set_error_handler(static fn (): bool => true);

        try {
            $encoded = iconv('UTF-8', $charset, $text);
        } finally {
            restore_error_handler();
        }

        return false === $encoded ? null : $encoded;
    }

    // Because PHP's iconv ends a stateful charset's text with the shift back to the initial state (ISO-2022-JP's ESC ( B after a kana), which git's checkout does not write, a text holding a character whose doubled encoding is not its encoding twice cannot be reproduced; a stateless charset writes every character the same way wherever it stands.
    private function isStateless(string $text, string $charset): bool
    {
        // Keyed by character, so each distinct character is converted once and a large file never holds a list of all its characters.
        $checked = [];
        $length = strlen($text);
        $offset = 0;

        while ($offset < $length) {
            $character = substr($text, $offset, $this->characterLength(ord($text[$offset])));
            $offset += strlen($character);

            if (isset($checked[$character])) {
                continue;
            }

            if ($this->converted($character.$character, $charset) !== $this->converted($character, $charset).$this->converted($character, $charset)) {
                return false;
            }

            $checked[$character] = true;
        }

        return true;
    }

    // Because the text is valid UTF-8 (iconv read it as such), its lead byte gives each character's length.
    private function characterLength(int $leadByte): int
    {
        return match (true) {
            $leadByte >= 0xF0 => 4,
            $leadByte >= 0xE0 => 3,
            $leadByte >= 0xC0 => 2,
            default => 1,
        };
    }
}
