# [BetterReflection] A trait alias is missing when the `use` block names the trait in another case

A fix is filed in the original library; the issue is filed for `phpstan/phpstan` (#4320, found in #4290). Versions: `phpstan/phpstan` 2.3.7 and 2.4.1 (the `ondrejmirtes/better-reflection` 6.75.0.6 fork bundled in its phar), PHP 8.5.12.

## What happens

`reproduce.php` compares PHP with BetterReflection for one trait and three classes that alias its method:

```
ExactCase::tryGo(): PHP says found, BetterReflection says found
OtherCaseQualifier::tryGo(): PHP says found, BetterReflection says missing
OtherCaseUse::tryGo(): PHP says found, BetterReflection says missing
```

- `ExactCase` writes `use Leaf { Leaf::go as protected tryGo; }`. The exact-case qualifier works.
- `OtherCaseQualifier` writes `use Leaf { LEAF::go as protected tryGo; }`.
- `OtherCaseUse` writes `use LEAF { go as protected tryGo; }`, with no qualifier at all.

A second trait, `insteadof`, a wrapper trait and PHPUnit's `TestCase`, as in #4320, are not needed. With them, only the qualifier of the alias counts: `LEAF::testGo insteadof SPARE; Leaf::testGo as protected testTry;` is found.

The cause is in `ReflectionClass::createMethodsFromTrait()`. It keys the used traits by their declared name (`$traits[$trait->getName()]`) and looks the alias up by the name as the `use` block writes it (`$traitsData['aliases']`), so `LEAF` finds no trait and the alias is skipped. The method hashes next to it are already compared in lower case. `getTraitAliases()` has the same lookup. With both names lowercased in a scratch copy, every case above is found.

`phpstan analyse` reports a false positive for the same code: `Call to an undefined method OtherCase::tryGo().` (`ISSUE.md` has the example).

## Expected

The alias is found, as in PHP, where class and trait names are case-insensitive.

## Effect in Intakt

PHPStan visits the alias as an `InClassMethodNode`, but `getNativeReflection()->getMethod()` throws a `ReflectionException` for it. `TestMethodCollector` makes that call, so a test case with such an alias stops the `phpstan` gate with `Internal error: Method ...::testTry() does not exist`. #4290 handles this in the gate. No class in `src/` has a `use` block with a trait qualifier.

## Upstream status

- **Pinned version:** still fails. `php upstream/phpstan-trait-alias-qualifier-case/reproduce.php` on `phpstan/phpstan` 2.4.1, also the newest release (2026-12-21), prints the three lines above and exits with 1. 2.3.7, the version of #4320, prints the same in a scratch Composer project.
- **Development branch:** still fails on `phpstan/phpstan-src` `2.4.x` at 88b163d (2026-12-23), in a scratch clone (`composer install --no-plugins --no-scripts`, `ondrejmirtes/better-reflection` 6.75.0.6 from source d435fe2) and as the built `phpstan/phpstan` 2.4.x-dev phar (d497d9e): the same three lines, exit 1.
- **Original library:** `Roave/BetterReflection` `6.76.x` at 929cb07 fails harder on the qualifier: `Call to a member function hasMethod() on null` in `createMethodsFromTrait()`. It finds the alias of `OtherCaseUse`.
- **Existing issues:** none for this case. Related: `phpstan/phpstan#16010` (open, Intakt's), the wrong visibility of an aliased method, in [`phpstan-trait-alias-drops-visibility`](../phpstan-trait-alias-drops-visibility/); `phpstan/phpstan#69`, `#4211` and `#4886` (closed), aliases missed for other reasons.
- **Checked:** 2026-12-23, `phpstan/phpstan-src` default branch `2.4.x` at 88b163d and the newest release 2.4.1. Searched, open, merged and closed: the `upstream/` folders; issues and pull requests in `phpstan/phpstan` (`trait alias case`, `trait insteadof case-insensitive`, `insteadof`, `createMethodsFromTrait`, `getTraitAliases`, `trait uppercase alias`, `trait alias undefined method`, `class.nameCase trait`), `phpstan/phpstan-src` (`trait alias`, `trait case-insensitive`, `insteadof`, `createMethodsFromTrait`, `getTraitAliases`), `ondrejmirtes/BetterReflection` (`trait`, `alias`, `case`) and `Roave/BetterReflection` (`trait alias`, `trait case`, `trait case-insensitive`, `insteadof`, `createMethodsFromTrait`, `getTraitAliases`); the commits of `phpstan/phpstan-src` from 2.3.7 to 88b163d whose message names a trait, and those on `src/Reflection` whose subject names a trait, an alias or a case; the fork's one commit after 6.75.0.6 (2a3df3f, no code of this kind); Roave's commits on `src/Reflection/ReflectionClass.php`; and the release notes of 2.4.0 and 2.4.1.
- **Pull requests and commits:** none found that fix it (checked 2026-12-23). Closest: `Roave/BetterReflection#1605` (open), which fixes the visibility bug in the same method and still fails on this case; `Roave/BetterReflection#762` (merged 2021), which made the method name in an adaptation case-insensitive, not the trait name; `Roave/BetterReflection#1452` (merged 2024), which keeps the case of the names `getTraitAliases()` returns.
- **Preferred form and target branch:** a fix pull request to `ondrejmirtes/BetterReflection` on `6.75.x`, then a bump of its version in `phpstan/phpstan-src` `2.4.x`; otherwise an issue on `phpstan/phpstan`. Source: the fork and `phpstan/phpstan-src` have issues disabled (repository settings, 2026-12-23), and the sources named in the related report. The fix looks small; none is prepared, so `ISSUE.md` holds the issue text.
- **Checked:** 2026-12-28 against `phpstan/phpstan` 2.4.1, still the newest release (still fails), `Roave/BetterReflection` `6.76.x` at 929cb07 and `ondrejmirtes/BetterReflection` `6.75.x` at 2a3df3f. No duplicate found (issues and pull requests, open and closed).
- **Fix in the original library:** `Roave/BetterReflection#1606`, filed on 2026-12-28, open. It compares the trait names in lower case, in `createMethodsFromTrait()` and `getTraitAliases()`.
- **Fix in PHPStan's copy:** the pull request above does not apply cleanly there. The same comparison, written into `6.75.x` in a scratch copy, lets the three lines above say "found", and `ReflectionClassTest` passes with the new test cases (429 tests).
- **Decision:** `filed as phpstan/phpstan#16109` on 2026-12-28 (`ISSUE.md` is the posted text), next to the pull request `Roave/BetterReflection#1606`. Next step: the review of the pull request, then the PHPStan release that contains the fix.
