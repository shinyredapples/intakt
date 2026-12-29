# PHPStan makes a sibling key optional after a nested offset write behind `?? throw`

Filed as `phpstan/phpstan#15997` on 2026-12-10. Versions: `phpstan/phpstan` 2.4.0 and 2.4.1 (Intakt's lock) fail; 2.3.7 passes; PHP 8.5.

## What happens

`Timeline.php` is the smallest shape: a list of sections, each with a list of periods shaped `array{when: string, events: list<string>}`. The last section and period are found with `array_key_last(...) ?? throw`, and only the period's `events` is written. Level max reports

```
Timeline.php:16:Function withEvent() should return list<array{name: string, periods: list<array{when: string, events: list<string>}>}> but returns non-empty-list<array{name: string, periods: list<array{when: string, events: list<string>}|array{when?: string, events: non-empty-list<string>}>}>. [identifier=return.type]
```

`when` was never touched, yet it becomes optional. With `if (null === ...) { return $sections; }` in place of both `?? throw`, 2.3.7, 2.4.0 and 2.4.1 pass. With that guard for `$period` alone (`$section` still from `?? throw`), all three fail one level up, with `name?: string`: an earlier version of this report said that variant passes.

## Expected

No error, as on 2.3.7: writing `events` leaves `when` as it was.

## Effect in Intakt

None today: the code that met it, the journey page's timeline reader, is gone (#5845). It wrote the whole period again (`when` and `events`) instead of its `events` alone.

## Upstream status

- **Pinned versions:** passes on 2.3.7, fails on 2.4.0 and on the locked 2.4.1 (2026-12-24, same message). `php upstream/phpstan-nested-offset-write-optional-key/reproduce.php`.
- **Development branch:** still fails with the same message on 2.4.x-dev@19f9de5 (`phpstan/phpstan-src` `2.4.x` at 19f9de5c5, 2026-12-10) and on 2.4.x-dev@88b163d (2026-12-24).
- **Checked:** 2026-12-10, default branch `2.4.x` at 19f9de5c5 and the newest release then, 2.4.0 (2026-12-04): `Timeline.php` alone in a scratch project per version (`composer require phpstan/phpstan:<v>`, `analyse --level=max --error-format=raw`), PHP 8.5. Duplicate search the same day over the `phpstan/phpstan` issues created since 2026-12-01 (`offset optional`, `array shape`, `nested offset`, `?? throw`, `regression 2.4`): none the same. Rerun on 2026-12-24 the same way on 2.3.7, 2.4.0, 2.4.1 (the newest release, 2026-12-21) and 2.4.x-dev@88b163d: only 2.3.7 passes.
- **Pull requests and commits:** none fixes it (checked 2026-12-10). The `phpstan/phpstan-src` `2.4.x` commits since 2.4.0 that touch offset writes (a9a54ee93, 18282108d, 628ef2618, 718090fd0) do not, as the run on 19f9de5c5 shows. Bisected: 0ce52958b (`phpstan/phpstan-src#7219`) is the first commit that fails and its parent a0e20aefd passes; reverting 0ce52958b alone on 19f9de5c5 does not make it pass.
- **Existing issue or pull request:** none for this shape before Intakt's own filing. Related, other shapes: phpstan/phpstan#15906 and #15907 (closed 2026-12-01, nested and sibling offset writes since phpstan-src#7245), #15958 (open, an offset write on a new key reported on mixed) and #15982 (open, a feature request). First search: `phpstan/phpstan` issues on 2026-12-09 (`when? optional offset list assign`, and every issue opened since 2026-12-03 that names `array shape` or `regression`).
- **Preferred form:** an issue on `phpstan/phpstan` with a playground link, which is how PHPStan takes bug reports.
- **Decision:** `filed as phpstan/phpstan#15997` ([link](https://github.com/phpstan/phpstan/issues/15997)) on 2026-12-10 with the owner's approval, playground https://phpstan.org/r/a673ef83-b005-4c10-8bf1-8259aaa86152; `ISSUE.md` holds the filed text. <!-- upstream-link: the issue this project filed -->
- **Status:** `filed as phpstan/phpstan#15997`: open, no replies (checked 2026-12-24). Watch it for a maintainer reply, and record the first release that passes. No code waits for the fix: `tests/JourneyPage/MermaidTimeline.php`, which would have gone back to a single nested write, was removed with the journey page's timeline (#5845).
- **State on 2026-12-28:** `phpstan/phpstan#15997` open. `phpstan/phpstan-src#7576`, by another author, proposes a fix; some of its checks fail (read on GitHub, #6200).
