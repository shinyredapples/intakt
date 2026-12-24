# PHPStan infers a class template from a method template argument as the bound when both share a union bound

Fixed upstream in 2.4.1. Versions: `phpstan/phpstan` 2.4.0 fails; 2.3.7 and 2.4.1 (Intakt's lock) pass; PHP 8.5.

## What happens

`Check.php` is the smallest shape: a class template `T of Reading|Metrics`, a constructor parameter typed `T|Down`, and a static factory with its own `S of Reading|Metrics` that returns `self<S>` from `new self($source)`. Level max reports

```
Check.php:38:Method Check::passed() should return Check<S of Metrics|Reading> but returns Check<Metrics|Reading>. [identifier=return.type]
```

The same file with a single-class bound (`T of Reading`, `S of Reading`) passes on 2.4.0, and so does a class bound that differs from the method's (`T of Reading|Metrics|Down` with a constructor parameter typed `T`).

## Expected

No error, as on 2.3.7: an argument of type `S` infers `T` as `S`, not as the bound of `S`.

## Effect in Intakt

`src/Core/Server/Contract/InfrastructureCheck.php` names the new check in `passed()` and `failed()` with a narrowing `@var self<S>`, written for 2.4.0. The reproduction passes on the locked 2.4.1, so both may return `new self(...)` directly again; that change is not made yet.

## Upstream status

- **Pinned versions:** passes on 2.3.7, fails on 2.4.0, passes on the locked 2.4.1 (2026-12-24). `php upstream/phpstan-template-union-bound-inference/reproduce.php`.
- **Development branch:** passes on 2.4.x-dev@19f9de5 (`phpstan/phpstan-src` `2.4.x` at 19f9de5c5, 2026-12-10) and on 2.4.x-dev@88b163d (2026-12-24).
- **Checked:** 2026-12-10, default branch `2.4.x` at 19f9de5c5 (passes) and the newest release then, 2.4.0 (2026-12-04, fails with `return.type` on line 38): `Check.php` alone in a scratch project per version (`composer require phpstan/phpstan:<v>`, `analyse --level=max --error-format=raw`), PHP 8.5. Rerun on 2026-12-24 the same way: 2.3.7 passes, 2.4.0 fails, 2.4.1 (the newest release, 2026-12-21) passes.
- **Pull requests and commits:** fixed by `phpstan/phpstan-src` commit 9009ca679 ("Infer a naked template of a union from the whole argument when no other member takes a part of it", 2026-12-07), with the test in 55d3e7925 ("Test a static factory that passes a template type with a union bound to a T|null constructor"). The tag 2.4.1 contains 9009ca679, 2.4.0 does not (compared on GitHub on 2026-12-24).
- **Existing issue or pull request:** none found. Searched `phpstan/phpstan` issues on 2026-12-09 (`template union bound return.type 2.4`, and every issue opened since 2026-12-03 that names `template`, `covariant`, `static factory template` or `"new self"`). Closest: phpstan/phpstan#15986 (an unbounded template inferred from itself, nested constant array), another shape.
- **Decision:** `fixed upstream` (2026-12-10), nothing to file. The first release that passes is 2.4.1 (recorded 2026-12-24).
