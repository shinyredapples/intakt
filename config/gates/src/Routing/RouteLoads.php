<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\RouteCollection;

final readonly class RouteLoads
{
    private const string CHANGED = 'Routes %s differ between the load the kernel\'s boot made and the one the gate made again, so the gate cannot judge a collection that changes between loads: register the same routes, with the same values, on every load.';

    private const string DIFFERS = 'The routes config registers differ when the gate follows copies of attribute routes, so a config route that replaces a copy cannot be told apart: register no route by the class of a loaded route.';

    /**
     * @param array{loaded: list<string>, routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>} $plain
     * @param array{loaded: list<string>, routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>} $followed
     *
     * @return array{routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, changed: list<string>, differs: list<string>}
     */
    public function merged(array $plain, array $followed): array
    {
        // Because the plain load registers the routes the application serves and the following one alone sees copies, the routes come from the plain load and each load's verdicts count; routes that differ between the loads fail the gate, since config then tells the following load apart.
        return [
            'routes' => $plain['routes'],
            'classes' => $plain['classes'],
            'unnamed' => $plain['unnamed'],
            'replaced' => $this->both($plain['replaced'], $followed['replaced']),
            // Because a name lost anywhere gets the finding that names no rename, it is left out of the names lost by their suffix.
            'lost' => array_values(array_diff($this->both($plain['lost'], $followed['lost']), $this->both($plain['lostAnywhere'], $followed['lostAnywhere']))),
            'lostAnywhere' => $this->both($plain['lostAnywhere'], $followed['lostAnywhere']),
            'unobserved' => $this->both($plain['unobserved'], $followed['unobserved']),
            'differs' => $plain['loaded'] === $followed['loaded'] ? [] : [self::DIFFERS],
            'changed' => $this->changedIn($this->both($plain['changed'], $followed['changed'])),
        ];
    }

    /**
     * @return list<string>|null
     */
    public function digestIn(mixed $answered): ?array
    {
        // Because two answers without a digest would compare equal, an answer counts only with exactly one SHA-256 digest.
        return is_array($answered) && [0] === array_keys($answered) && is_string($answered[0]) && 1 === preg_match('/\A[0-9a-f]{64}\z/', $answered[0]) ? [$answered[0]] : null;
    }

    /**
     * @param list<string> $plain
     * @param list<string> $followed
     *
     * @return list<string>
     */
    private function both(array $plain, array $followed): array
    {
        return array_values(array_unique([...$plain, ...$followed]));
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function changedIn(array $names): array
    {
        // Because the gate judges the boot's collection by what the reload recorded, one finding names every route that differs between them.
        return [] === $names ? [] : [sprintf(self::CHANGED, implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', $names)))];
    }
}
