<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MachineAddressLines
{
    private const string IPV4 = '~(?<![\w.])\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(?!\w|\.\d)~';

    // Without the leading slash, so this file is no match.
    private const array REFUSED_PATH_ROOTS = ['home', 'srv', 'opt', 'root'];

    // Because only real container paths may pass: exact paths of the CI image, never a prefix.
    private const array CONTAINER_PATHS = ['home/ci'];

    // Because the check fails closed, only a character that could join a longer path stops a start.
    private const string PATH_CONTINUES = '#[\w.\-~/]$#';

    private const string QUOTES = "\"'`";

    // Because a name may hold a comma, a comma does not end a path.
    private const string UNQUOTED_PATH_ENDS = " \t\r\"'`:()[]<>{};";

    // Because shell joins a quote and the text after it into one word; `:` ends a mount.
    private const string WORD_ENDS = '~^(?:$|[\s,;:)\]}>])~';

    // Because a sentence ends like a PHP operand, spacing decides: both sides or neither.
    private const string CONCATENATION = '~(?:\$\w+(?:(?:\??->|::)\w+)*|[)\]\'"])(?:\.|\s+\.\s+)$~';

    // Because scheme://root@host names a user, not a path.
    private const string LOCAL_AUTHORITY = '~(?:://|\bfile://localhost)$~i';

    public function __construct(private string $text, private string $path)
    {
    }

    /**
     * @return array<int, list<string>>
     */
    public function addressesByLineNumber(): array
    {
        $found = [];

        foreach (explode("\n", $this->text) as $index => $line) {
            $addresses = [...$this->privateAddressesIn($line), ...$this->machinePathsIn($line)];

            if ([] !== $addresses) {
                $found[$index + 1] = $addresses;
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function privateAddressesIn(string $line): array
    {
        preg_match_all(self::IPV4, $line, $matches);

        return array_values(array_map(
            static fn (string $address): string => 'private network address '.$address,
            array_filter($matches[0], $this->isPrivate(...)),
        ));
    }

    private function isPrivate(string $address): bool
    {
        return false !== filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            && false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE);
    }

    /**
     * @return list<string>
     */
    private function machinePathsIn(string $line): array
    {
        preg_match_all('~/(?:'.implode('|', self::REFUSED_PATH_ROOTS).')(?![\w-]|\.\w)~', $line, $matches, PREG_OFFSET_CAPTURE);

        $paths = [];

        foreach ($matches[0] as [, $offset]) {
            [$path, $after] = $this->wholePathAt($line, $offset);

            if ($this->startsAPath($line, $offset) && !$this->isContainerPath($path, $after)) {
                $paths[] = 'machine path '.rtrim($path, '.,');
            }
        }

        return $paths;
    }

    // Because a quoted path may hold any character up to its closing quote.
    /**
     * @return array{string, string}
     */
    private function wholePathAt(string $line, int $offset): array
    {
        $quote = $offset > 0 && str_contains(self::QUOTES, $line[$offset - 1]) ? $line[$offset - 1] : null;
        $rest = substr($line, $offset);
        $length = null === $quote ? strcspn($rest, self::UNQUOTED_PATH_ENDS) : strcspn($rest, $quote);

        return [substr($rest, 0, $length), substr($rest, $length + (null === $quote ? 0 : 1))];
    }

    private function startsAPath(string $line, int $offset): bool
    {
        $before = substr($line, 0, $offset);

        if ('' === $before || 1 === preg_match(self::LOCAL_AUTHORITY, $before)) {
            return true;
        }

        if (1 === preg_match(self::PATH_CONTINUES, $before)) {
            return false;
        }

        return !$this->isPhpSuffix($before);
    }

    // Because $root.'/x' is a suffix; outside PHP a period is no operator.
    private function isPhpSuffix(string $before): bool
    {
        return str_ends_with($this->path, '.php')
            && str_contains(self::QUOTES, $before[-1])
            && 1 === preg_match(self::CONCATENATION, substr($before, 0, -1));
    }

    private function isContainerPath(string $path, string $after): bool
    {
        return in_array(substr($path, 1), self::CONTAINER_PATHS, true) && 1 === preg_match(self::WORD_ENDS, $after);
    }
}
