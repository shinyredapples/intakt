# PHPStan infers a class template from a method template argument as the bound when both share a union bound

Versions: `phpstan/phpstan` 2.4.0 fails; 2.3.7 (Intakt's lock) passes; PHP 8.5.

## What happens

`Check.php` is the smallest shape: a class template `T of Reading|Metrics`, a constructor parameter typed `T|Down`, and a static factory with its own `S of Reading|Metrics` that returns `self<S>` from `new self($source)`. Level max reports

```
Check.php:32:Method Check::passed() should return Check<S of Metrics|Reading> but returns Check<Metrics|Reading>. [identifier=return.type]
```

The same file with a single-class bound (`T of Reading`, `S of Reading`) passes on 2.4.0, and so does a class bound that differs from the method's (`T of Reading|Metrics|Down` with a constructor parameter typed `T`).

## Expected

No error, as on 2.3.7: an argument of type `S` infers `T` as `S`, not as the bound of `S`.

## Effect in Intakt

`src/Core/Server/Contract/InfrastructureCheck.php` names the new check in `passed()` and `failed()` with a narrowing `@var self<S>`. Once this passes, both return `new self(...)` directly again.

## Upstream status

- **Pinned versions:** passes on 2.3.7, fails on 2.4.0 (the version Dependabot pull request #4646 moves to). `php upstream/phpstan-template-union-bound-inference/reproduce.php`.
- **Development branch:** not checked.
- **Existing issue or pull request:** none found. Searched `phpstan/phpstan` issues on 2026-12-09 (`template union bound return.type 2.4`, and every issue opened since 2026-12-03 that names `template`, `covariant`, `static factory template` or `"new self"`). Closest: phpstan/phpstan#15986 (an unbounded template inferred from itself, nested constant array), another shape.
- **Decision:** draft, not filed.
