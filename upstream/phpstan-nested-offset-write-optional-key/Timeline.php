<?php

declare(strict_types=1);

/**
 * @param list<array{name: string, periods: list<array{when: string, events: list<string>}>}> $sections
 *
 * @return list<array{name: string, periods: list<array{when: string, events: list<string>}>}>
 */
function withEvent(array $sections, string $event): array
{
    $section = array_key_last($sections) ?? throw new LogicException('no section');
    $period = array_key_last($sections[$section]['periods']) ?? throw new LogicException('no period');
    $sections[$section]['periods'][$period]['events'] = [...$sections[$section]['periods'][$period]['events'], $event];

    return $sections;
}
