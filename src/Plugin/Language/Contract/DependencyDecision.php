<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

final readonly class DependencyDecision
{
    // `identity` names the dependency change itself, because an answer to it holds whatever the rules say; null when a part of the change could not be read, which is then no decision yet.
    /**
     * @param list<DependencyFinding> $findings
     * @param list<NewPackage>        $newPackages
     */
    private function __construct(
        public array $findings,
        public array $newPackages,
        public ?string $identity,
    ) {
    }

    /**
     * @param list<DependencyFinding> $findings
     * @param list<NewPackage>        $newPackages
     */
    public static function of(array $findings, array $newPackages, ?string $identity = null): self
    {
        $unique = [];
        foreach ($findings as $finding) {
            $unique[strlen($finding->subject).':'.$finding->subject.$finding->reason] = $finding;
        }

        $byName = [];
        foreach ($newPackages as $package) {
            $byName[$package->name] = $package;
        }

        $newPackages = array_values($byName);
        usort($newPackages, static fn (NewPackage $one, NewPackage $other): int => $one->name <=> $other->name);

        return new self(array_values($unique), $newPackages, $identity);
    }

    // A file that cannot be read hides what changed, so it needs the owner like any change the rules do not clear.
    public static function unreadable(string $subject, string $reason): self
    {
        return new self([new DependencyFinding($subject, $reason)], [], null);
    }

    // One decision per merge base, because a criss-cross history has several and no choice of one may hide a package.
    public static function combined(self $first, self ...$others): self
    {
        $findings = $first->findings;
        $newPackages = $first->newPackages;
        foreach ($others as $other) {
            $findings = [...$findings, ...$other->findings];
            $newPackages = [...$newPackages, ...$other->newPackages];
        }

        return self::of($findings, $newPackages, self::combinedIdentity($first, ...$others));
    }

    public function needsOwner(): bool
    {
        return [] !== $this->findings;
    }

    // None as soon as one reading has none, because what it could not read may be the part that changed.
    private static function combinedIdentity(self $first, self ...$others): ?string
    {
        $identities = array_map(static fn (self $decision): ?string => $decision->identity, [$first, ...$others]);
        if (in_array(null, $identities, true)) {
            return null;
        }

        $unique = array_values(array_unique($identities));
        sort($unique, SORT_STRING);

        return 1 === count($unique) ? $unique[0] : hash('sha256', serialize($unique));
    }
}
