<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MachineAddressesGate implements Gate
{
    private const int BINARY_PROBE_LENGTH = 8000;

    private const string HOW_TO_COMPLY = 'use localhost, loopback, a documentation range such as 192.0.2.0/24 or 2001:db8::/32, or a relative path (rule: no addresses of real networks and no machine paths in the repository)';

    // Because the gate's own tests must plant the addresses it refuses, they are exempt.
    private const array OWN_FIXTURES = ['tests/Gates/MachineAddressLinesTest.php', 'tests/Gates/MachineAddressesGateTest.php'];

    public function name(): string
    {
        return 'addresses';
    }

    public function run(Workspace $workspace): GateResult
    {
        try {
            $findings = $this->findings($workspace);
        } catch (ScopeFailure $failure) {
            return GateResult::failedBecause($this->name(), $failure->getMessage());
        }

        return [] === $findings ? GateResult::passed($this->name()) : GateResult::withFindings($this->name(), $findings);
    }

    /**
     * @return list<string>
     */
    private function findings(Workspace $workspace): array
    {
        $findings = [];

        foreach (array_diff($workspace->repositoryFiles(), self::OWN_FIXTURES) as $path) {
            foreach ($this->addressesByLineNumberOf($workspace->root.'/'.$path, $path) as $line => $addresses) {
                $findings[] = $path.':'.$line.': '.implode(', ', $addresses).'; '.self::HOW_TO_COMPLY;
            }
        }

        return $findings;
    }

    /**
     * @return array<int, list<string>>
     */
    private function addressesByLineNumberOf(string $file, string $path): array
    {
        if (!is_link($file)) {
            return new MachineAddressLines($this->textOf($file), $path)->addressesByLineNumber();
        }

        $addresses = new MachineAddressLines($this->linkTargetOf($file), $path)->addressesOfOnePath();

        return [] === $addresses ? [] : [1 => $addresses];
    }

    private function textOf(string $file): string
    {
        if (!is_file($file)) {
            return '';
        }

        $contents = file_get_contents($file);

        if (false === $contents) {
            throw new ScopeFailure('cannot read '.$file);
        }

        return str_contains(substr($contents, 0, self::BINARY_PROBE_LENGTH), "\0") ? '' : $contents;
    }

    // Because git stores a symlink as its target text; never follow it.
    private function linkTargetOf(string $file): string
    {
        $target = readlink($file);

        if (false === $target) {
            throw new ScopeFailure('cannot read the link '.$file);
        }

        return $target;
    }
}
