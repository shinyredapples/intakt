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

    // Because the check fails closed, a root starts a path unless the character before it can belong to a longer path or URL.
    private const string PATH_CONTINUES = '#[\w.\-~/]$#';

    private const string QUOTES = "\"'`";

    // Because an unquoted path ends where a shell word, a mount option or a Markdown link ends, these characters close it; a comma, which a name may hold, does not.
    private const string UNQUOTED_PATH_ENDS = " \t\r\"'`:()[]<>{};";

    // Because shell joins a quoted part and the text right after it into one word, the container path passes only where its word ends; `:` ends a mount path.
    private const string WORD_ENDS = '~^(?:$|[\s,;:)\]}>])~';

    // Because a sentence ends in the same characters as a PHP operand, the spacing decides: a concatenating period has whitespace on both sides or on neither.
    private const string CONCATENATION = '~(?:\$\w+(?:(?:\??->|::)\w+)*|[)\]\'"])(?:\.|\s+\.\s+)$~';

    // Because a URL authority such as scheme://root@host is no path, only an empty authority or a file URL's localhost precedes one.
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
        preg_match_all($this->pathPattern(), $line, $matches, PREG_OFFSET_CAPTURE);

        $paths = [];

        foreach ($matches[0] as [, $offset]) {
            if (!$this->startsAPath($line, $offset)) {
                continue;
            }

            [$path, $rest] = $this->wholePathAt($line, $offset);

            if (!$this->isContainerPath($path, $rest)) {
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

    // Because a quote after PHP's concatenation operator opens a suffix of a longer path, such as $root.'/x', it starts no absolute path; elsewhere a period is never an operator.
    private function isPhpSuffix(string $before): bool
    {
        return str_ends_with($this->path, '.php')
            && str_contains(self::QUOTES, $before[-1])
            && 1 === preg_match(self::CONCATENATION, substr($before, 0, -1));
    }

    /**
     * Because a quoted path may hold any character up to its closing quote, it is compared whole, so only the exact container path passes.
     *
     * @return array{string, string} the path and the text after it (after its closing quote, if quoted)
     */
    private function wholePathAt(string $line, int $offset): array
    {
        $quote = $offset > 0 && str_contains(self::QUOTES, $line[$offset - 1]) ? $line[$offset - 1] : null;
        $rest = substr($line, $offset);
        $length = null === $quote ? strcspn($rest, self::UNQUOTED_PATH_ENDS) : strcspn($rest, $quote);
        $after = substr($rest, $length + (null === $quote ? 0 : 1));

        return [substr($rest, 0, $length), $after];
    }

    private function isContainerPath(string $path, string $after): bool
    {
        return in_array(substr($path, 1), self::CONTAINER_PATHS, true) && 1 === preg_match(self::WORD_ENDS, $after);
    }
}
