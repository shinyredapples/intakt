# PHPStan makes a sibling key optional after a nested offset write behind `?? throw`

Versions: `phpstan/phpstan` 2.4.0 fails; 2.3.7 (Intakt's lock) passes; PHP 8.5.

## What happens

`Timeline.php` is the smallest shape: a list of sections, each with a list of periods shaped `array{when: string, events: list<string>}`. The last section and period are found with `array_key_last(...) ?? throw`, and only the period's `events` is written. Level max reports

```
Timeline.php:16:Function withEvent() should return list<array{name: string, periods: list<array{when: string, events: list<string>}>}> but returns non-empty-list<array{name: string, periods: list<array{when: string, events: list<string>}|array{when?: string, events: non-empty-list<string>}>}>. [identifier=return.type]
```

`when` was never touched, yet it becomes optional. With `if (null === $period) { return $sections; }` instead of `?? throw`, 2.4.0 passes.

## Expected

No error, as on 2.3.7: writing `events` leaves `when` as it was.

## Effect in Intakt

`tests/JourneyPage/MermaidTimeline.php` writes the whole period again (`when` and `events`) instead of its `events` alone. Once this passes, the single nested write comes back.

## Upstream status

- **Pinned versions:** passes on 2.3.7, fails on 2.4.0 (the version Dependabot pull request #4646 moves to). `php upstream/phpstan-nested-offset-write-optional-key/reproduce.php`.
- **Development branch:** not checked.
- **Existing issue or pull request:** none for this shape. Searched `phpstan/phpstan` issues on 2026-12-09 (`when? optional offset list assign`, and every issue opened since 2026-12-03 that names `array shape` or `regression`). Related: phpstan/phpstan#15906 (offsets known to exist become optional again after another offset write, since phpstan-src#7245), closed on 2026-12-01 with four other shapes; phpstan/phpstan#15982 (open), a feature request for more precise shapes after an offset write.
- **Decision:** draft, not filed; a comment on phpstan/phpstan#15906 or a new issue that links it.
