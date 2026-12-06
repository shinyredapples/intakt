<?php

declare(strict_types=1);

namespace Intakt\Gates;

use PhpToken;

final readonly class MachineAddressLines
{
    private const string IPV4 = '~(?<![\w.])\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(?!\w|\.\d)~';

    // Without the leading slash, so this file is no match.
    private const array REFUSED_PATH_ROOTS = ['home', 'srv', 'opt', 'root'];

    // Because only real container paths may pass: exact paths of the CI image, never a prefix.
    private const array CONTAINER_PATHS = ['home/ci'];

    // Because the check fails closed, only a character that could join a longer path stops a start.
    private const string PATH_CONTINUES = '#[\w.\-~/]$#';

    // Because Linux reads `/./`, `/../` and repeated separators before a root as the root itself, while `//root@` names a URL user.
    private const string RESOLVED_SEGMENTS = '#(?:/\.{0,2})+$#';

    private const string QUOTES = "\"'`";

    // Because a name may hold a comma, a comma does not end a path.
    private const string UNQUOTED_PATH_ENDS = " \t\r\"'`:()[]<>{};";

    // Because shell joins a quote and the text after it into one word.
    private const string WORD_ENDS = '~^(?:$|[\s,;)\]}>])~';

    // Because the CI mounts the container home with `--tmpfs <path>:<options>`, and a colon elsewhere names a longer path.
    private const string MOUNT_OPTION = '(?:rw|exec|(?:uid|gid|mode)=\d+|size=\d+[kmg]?)';

    private const string MOUNT_OPTIONS = '~^:'.self::MOUNT_OPTION.'(?:,'.self::MOUNT_OPTION.')*(?:$|[\s;)\]}>])~';

    private const string MOUNT_FLAG = '~--tmpfs $~';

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
        $suffixes = $this->phpSuffixQuotes();
        $lineStart = 0;

        foreach (explode("\n", $this->text) as $index => $line) {
            $addresses = [...$this->privateAddressesIn($line), ...$this->machinePathsIn($line, $lineStart, $suffixes)];

            if ([] !== $addresses) {
                $found[$index + 1] = $addresses;
            }

            $lineStart += strlen($line) + 1;
        }

        return $found;
    }

    // Because git stores a link target as one literal path, shell word rules do not apply to it.
    /**
     * @return list<string>
     */
    public function addressesOfOnePath(): array
    {
        if (in_array($this->text, array_map(static fn (string $path): string => '/'.$path, self::CONTAINER_PATHS), true)) {
            return [];
        }

        $paths = [];

        foreach (array_unique([$this->text, $this->resolved()]) as $target) {
            foreach ($this->pathsStartingIn($target, 0, []) as [$path]) {
                $paths[] = 'machine path '.rtrim($path, '.,');
            }
        }

        return [...$this->privateAddressesIn($this->text), ...array_values(array_unique($paths))];
    }

    // Because Linux skips `.` segments and repeated separators and climbs at `..`, while the raw text stays checked as well.
    private function resolved(): string
    {
        if (!str_starts_with($this->text, '/')) {
            return $this->text;
        }

        $segments = [];

        foreach (explode('/', $this->text) as $segment) {
            match ($segment) {
                '', '.' => null,
                '..' => array_pop($segments),
                default => $segments[] = $segment,
            };
        }

        return '/'.implode('/', $segments);
    }

    // Because $root.'/x' is a suffix, but a comment, heredoc or backtick is no operand.
    /**
     * @return array<int, true>
     */
    private function phpSuffixQuotes(): array
    {
        if (!str_ends_with($this->path, '.php')) {
            return [];
        }

        $quotes = [];
        $previous = null;

        foreach (PhpToken::tokenize($this->text) as $token) {
            if ($token->is(T_WHITESPACE)) {
                continue;
            }

            if ($token->is(T_CONSTANT_ENCAPSED_STRING) && true === $previous?->is('.')) {
                $quotes[$token->pos] = true;
            }

            $previous = $token;
        }

        return $quotes;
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
     * @param array<int, true> $suffixes
     *
     * @return list<string>
     */
    private function machinePathsIn(string $line, int $lineStart, array $suffixes): array
    {
        $paths = [];

        foreach ($this->pathsStartingIn($line, $lineStart, $suffixes) as [$path, $after, $before]) {
            if (!$this->isContainerPath($path, $after, $before)) {
                $paths[] = 'machine path '.rtrim($path, '.,');
            }
        }

        return $paths;
    }

    /**
     * @param array<int, true> $suffixes
     *
     * @return list<array{string, string, string}>
     */
    private function pathsStartingIn(string $line, int $lineStart, array $suffixes): array
    {
        preg_match_all('~/(?:'.implode('|', self::REFUSED_PATH_ROOTS).')(?![\w-]|\.\w)~', $line, $matches, PREG_OFFSET_CAPTURE);

        $starts = [];

        foreach ($matches[0] as [, $offset]) {
            [$path, $after] = $this->wholePathAt($line, $offset);

            if ($this->startsAPath($line, $offset) && !isset($suffixes[$lineStart + $offset - 1])) {
                $starts[] = [$path, $after, substr($line, 0, $offset)];
            }
        }

        return $starts;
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

        if (1 === preg_match(self::RESOLVED_SEGMENTS, $before, $segments) && '/' !== $segments[0]) {
            $before = substr($before, 0, -strlen($segments[0]));
        }

        if ('' === $before || 1 === preg_match(self::LOCAL_AUTHORITY, $before)) {
            return true;
        }

        return 1 !== preg_match(self::PATH_CONTINUES, $before);
    }

    private function isContainerPath(string $path, string $after, string $before): bool
    {
        if (!in_array(substr($path, 1), self::CONTAINER_PATHS, true)) {
            return false;
        }

        return 1 === preg_match(self::WORD_ENDS, $after)
            || (1 === preg_match(self::MOUNT_FLAG, $before) && 1 === preg_match(self::MOUNT_OPTIONS, $after));
    }
}
