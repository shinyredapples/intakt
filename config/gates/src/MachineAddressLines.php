<?php

declare(strict_types=1);

namespace Intakt\Gates;

use PhpToken;

final readonly class MachineAddressLines
{
    // Because Markdown emphasis wraps an address in `_`, an underscore does not join it to a word.
    private const string IPV4 = '~(?<![\dA-Za-z.])\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(?![\dA-Za-z]|\.\d)~';

    // Without the leading slash, so this file is no match.
    private const array REFUSED_PATH_ROOTS = ['home', 'srv', 'opt', 'root'];

    // Because only real container paths may pass: exact paths of the CI image, never a prefix.
    private const array CONTAINER_PATHS = ['home/ci'];

    // Because the check fails closed, only characters that could join a longer path stop a start.
    private const string PATH_RUN = '#[\w.\-~/]*$#';

    // Because the `-` of a shell default value `${NAME:-` is an operator, not a path character.
    private const string SHELL_DEFAULT = '~\$\{\w+:?-$~';

    // Because a quoted name may hold a space or `+`, an earlier path that climbs back to `/` may start anywhere a path can.
    private const string ABSOLUTE_START = '#(?<![\w.\-~/])/#';

    // Because `scheme://` followed by a name is a URL authority, such as the user of `mysql://root@db`, not a path.
    private const string URL_AUTHORITY = '#^//(?!/)|^/$#';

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
    private const string LOCAL_AUTHORITY = '~(?:://|\bfile://localhost)/*$~i';

    // Because `file://localhost/` names this machine, the path after `localhost` resolves like an empty authority.
    private const string LOCAL_FILE_HOST = '~\bfile:\K//localhost(?=/)~i';

    // Because Markdown emphasis opens with `_` where no path character comes before it, and may hold a URL or a name with `+` before the root, while `_` inside a name stays part of it.
    private const string EMPHASIS_OPENING = '#(?<![\w.\-~/])_+(?=\S*$)#';

    // Because a run of `_` after a bare root closes emphasis wherever it opened (no root ends in `_`), while `/srv_cache` names another directory.
    private const string EMPHASIS_CLOSING = '_+(?![\w-]|\.\w)';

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

        $targets = array_values(array_unique([$this->text, $this->resolved()]));
        $starts = array_merge(...array_map(fn (string $target): array => $this->pathsStartingIn($target, 0, []), $targets));
        $paths = array_map(static fn (array $start): string => 'machine path '.rtrim($start[0], '.,'), $starts);

        return [...$this->privateAddressesIn($this->text), ...array_values(array_unique($paths))];
    }

    // Because Linux skips `.` segments and repeated separators and climbs at `..`, while the raw text stays checked as well.
    private function resolved(): string
    {
        return str_starts_with($this->text, '/') ? $this->resolvedPath($this->text) : $this->text;
    }

    private function resolvedPath(string $absolutePath): string
    {
        $segments = [];

        foreach (explode('/', $absolutePath) as $segment) {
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
        preg_match_all('~/(?:'.implode('|', self::REFUSED_PATH_ROOTS).')(?:(?![\w-]|\.\w)|(?<closing>(?='.self::EMPHASIS_CLOSING.')))~', $line, $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        $starts = [];

        foreach ($matches[0] as $index => [, $offset]) {
            [$path, $after] = $this->wholePathAt($line, $offset);
            [$closing, $rootEnd] = $matches['closing'][$index];

            if (null !== $closing && '' === trim(substr($path, $rootEnd - $offset), '_.,')) {
                $path = substr($path, 0, $rootEnd - $offset);
            }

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

    // Because Linux reads `/tmp/../`, `/./` or `//` before a root as the root itself, an absolute run that resolves to `/` starts the path.
    private function startsAPath(string $line, int $offset): bool
    {
        $written = substr($line, 0, $offset);
        $before = (string) preg_replace([self::EMPHASIS_OPENING, self::LOCAL_FILE_HOST], [' ', '//'], $written);

        if ('' === $before || 1 === preg_match(self::SHELL_DEFAULT, $written) || 1 === preg_match(self::LOCAL_AUTHORITY, $before) || 1 !== preg_match(self::PATH_RUN, $before, $run) || '' === $run[0]) {
            return true;
        }

        preg_match_all(self::ABSOLUTE_START, $before, $slashes, PREG_OFFSET_CAPTURE);

        foreach ($slashes[0] as [, $start]) {
            if ($this->climbsToTheRoot($before, $start)) {
                return true;
            }
        }

        return false;
    }

    // Because a space or `;` outside quotes ends a shell argument, a run only climbs to `/` while it stays one path.
    private function climbsToTheRoot(string $before, int $start): bool
    {
        $earlier = substr($before, $start);
        $authority = $start > 0 && ':' === $before[$start - 1] && 1 === preg_match(self::URL_AUTHORITY, $earlier);

        return !$authority && $earlier === $this->wholePathAt($before, $start)[0] && '/' === $this->resolvedPath($earlier);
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
