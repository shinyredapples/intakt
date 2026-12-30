<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

final readonly class DependencyDecision
{
    // `identity` names the dependency change itself, because an answer to it holds whatever the rules say. A file that is there and makes no sense has one too, because reading it again never helps; null only after a failed read, which is no decision yet.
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
    public static function combined(self ...$decisions): self
    {
        // Never routine, because without a base there is nothing the change was judged against.
        if ([] === $decisions) {
            return self::unreadable('the change', 'there was nothing to compare it with');
        }

        $findings = [];
        $newPackages = [];
        foreach ($decisions as $decision) {
            $findings = [...$findings, ...$decision->findings];
            $newPackages = [...$newPackages, ...$decision->newPackages];
        }

        return self::of($findings, $newPackages, self::combinedIdentity(...$decisions));
    }

    public function needsOwner(): bool
    {
        return [] !== $this->findings;
    }

    // None as soon as one reading has none, because what it could not read may be the part that changed.
    private static function combinedIdentity(self ...$decisions): ?string
    {
        $identities = array_map(static fn (self $decision): ?string => $decision->identity, $decisions);
        if (in_array(null, $identities, true)) {
            return null;
        }

        $unique = array_values(array_unique($identities));
        sort($unique, SORT_STRING);

        return 1 === count($unique) ? $unique[0] : hash('sha256', serialize($unique));
    }
}
