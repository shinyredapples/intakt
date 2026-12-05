<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MachineAddressLines
{
    private const string IPV4 = '~(?<![\w.])\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}(?!\w|\.\d)~';

    // Written without the leading slash so the gate's own code is no match: the home, service, add-on software and root-user directories of a Linux host.
    private const array REFUSED_PATH_ROOTS = ['home/', 'srv/', 'opt/', 'root'];

    // Because only real container paths may pass, each entry is an exact path of the project's own CI image (its WORKDIR, the CI user's home), never a whole home or service prefix.
    private const array CONTAINER_PATHS = ['home/ci'];

    private const string PATH_STARTS = " \t\"'`=:";

    private const string QUOTES = "\"'`";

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

        foreach ($matches[0] as [$match, $offset]) {
            $path = rtrim($match, '.');

            if ($this->startsAPath($line, $offset) && !$this->isContainerPath($path)) {
                $paths[] = 'machine path '.$path;
            }
        }

        return $paths;
    }

    private function pathPattern(): string
    {
        $roots = array_map(
            static fn (string $root): string => preg_quote($root, '~').(str_ends_with($root, '/') ? '' : '(?![\w-]|\.\w)'),
            self::REFUSED_PATH_ROOTS,
        );

        return '~/(?:'.implode('|', $roots).')[\w./-]*~';
    }

    // Because a quote after PHP's concatenation operator opens a suffix of a longer path, such as $root.'/home', it starts no absolute path.
    private function startsAPath(string $line, int $offset): bool
    {
        if (0 === $offset) {
            return true;
        }

        $before = $line[$offset - 1];

        if (!str_contains(self::PATH_STARTS, $before)) {
            return false;
        }

        return !str_contains(self::QUOTES, $before) || !str_ends_with(rtrim(substr($line, 0, $offset - 1)), '.');
    }

    private function isContainerPath(string $path): bool
    {
        return in_array(ltrim($path, '/'), self::CONTAINER_PATHS, true);
    }
}
