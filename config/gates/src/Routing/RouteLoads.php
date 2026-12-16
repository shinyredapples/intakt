<?php

declare(strict_types=1);

namespace Intakt\Gates\Routing;

use Symfony\Component\Routing\RouteCollection;

final readonly class RouteLoads
{
    private const string DIFFERS = 'The routes config registers differ when the gate follows copies of attribute routes, so a config route that replaces a copy cannot be told apart: register no route by the class of a loaded route.';

    /**
     * @param array{loaded: list<string>, routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>} $plain
     * @param array{loaded: list<string>, routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>} $followed
     *
     * @return array{routes: RouteCollection, classes: list<string>, unnamed: list<string>, replaced: list<string>, lost: list<string>, lostAnywhere: list<string>, unobserved: list<string>, differs: list<string>}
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
        ];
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
}
