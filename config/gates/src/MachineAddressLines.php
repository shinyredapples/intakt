<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MachineAddressLines
{
    private const string IPV4 = '~(?<![\w.])\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(?!\w|\.\d)~';

    // Written without the leading slash so the gate's own code is no match: the home, service, add-on software and root-user directories of a Linux host.
    private const array REFUSED_PATH_ROOTS = ['home', 'srv', 'opt', 'root'];

    // Because only real container paths may pass, each entry is an exact path of the project's own CI image (its WORKDIR, the CI user's home), never a whole home or service prefix.
    private const array CONTAINER_PATHS = ['home/ci'];

    private const string PATH_STARTS = " \t\"'`=:([{<>|,";

    private const string QUOTES = "\"'`";

    // Because an unquoted path ends where a shell word, a mount option or a Markdown link ends, these characters close it; a comma does not, since a directory name may hold one.
    private const string UNQUOTED_PATH_ENDS = " \t\r\"'`:()[]<>{};";

    // Because a sentence ends in the same characters as a PHP operand, the spacing decides: the period after an operand is a concatenation only with no whitespace on either side or with whitespace on both.
    private const string CONCATENATION = '~(?:\$\w+(?:(?:\??->|::)\w+)*|[)\]\'"])(?:\.|\s+\.\s+)$~';

    // Because a URL authority such as scheme://root@host is no path, a path follows a URL scheme only after an empty authority or the localhost of a file URL.
    private const string LOCAL_AUTHORITY = '~(?:://|\bfile://localhost)$~';

    public function __construct(private string $text)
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
        preg_match_all($this->pathPattern(), $line, $matches, PREG_OFFSET_CAPTURE);

        $paths = [];

        foreach ($matches[0] as [, $offset]) {
            if (!$this->startsAPath($line, $offset)) {
                continue;
            }

            $path = $this->wholePathAt($line, $offset);

            if (!$this->isContainerPath($path)) {
                $paths[] = 'machine path '.rtrim($path, '.,');
            }
        }

        return $paths;
    }

    private function pathPattern(): string
    {
        $roots = array_map(static fn (string $root): string => preg_quote($root, '~'), self::REFUSED_PATH_ROOTS);

        return '~/(?:'.implode('|', $roots).')(?![\w-]|\.\w)~';
    }

    // Because a quote after PHP's concatenation operator opens a suffix of a longer path, such as $root.'/home', it starts no absolute path.
    private function startsAPath(string $line, int $offset): bool
    {
        if (0 === $offset) {
            return true;
        }

        $before = substr($line, 0, $offset);
        $last = $before[-1];

        if (1 === preg_match(self::LOCAL_AUTHORITY, $before)) {
            return true;
        }

        if (!str_contains(self::PATH_STARTS, $last)) {
            return false;
        }

        return !str_contains(self::QUOTES, $last) || 1 !== preg_match(self::CONCATENATION, substr($before, 0, -1));
    }

    // Because a quoted path may hold any character up to its closing quote, it is compared whole, so only the exact container path passes.
    private function wholePathAt(string $line, int $offset): string
    {
        $quote = $offset > 0 && str_contains(self::QUOTES, $line[$offset - 1]) ? $line[$offset - 1] : null;
        $rest = substr($line, $offset);

        return null === $quote
            ? substr($rest, 0, strcspn($rest, self::UNQUOTED_PATH_ENDS))
            : substr($rest, 0, strcspn($rest, $quote));
    }

    private function isContainerPath(string $path): bool
    {
        return in_array(substr($path, 1), self::CONTAINER_PATHS, true);
    }
}
