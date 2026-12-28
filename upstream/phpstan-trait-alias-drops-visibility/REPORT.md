# [BetterReflection] A trait method that one `use` both aliases and changes the visibility of gets the wrong visibility

Filed as [phpstan/phpstan#16010](https://github.com/phpstan/phpstan/issues/16010) on 2026-12-11. Versions: `phpstan/phpstan` 2.3.7 and 2.4.0 (the `ondrejmirtes/better-reflection` fork bundled in its phar), PHP 8.5.12 and 8.4.27.

## What happens

`ReflectionClass::createMethodsFromTrait()` keeps one modifier per trait method (`traitsData['modifiers']`, keyed by trait and method) and applies it like this:

- when the method also has an alias, the method under its own name keeps the trait's visibility, so `testRuns as private;` is lost;
- every alias of the method gets that one stored modifier, so an alias without a modifier takes the visibility of another adaptation of the same method.

`reproduce.php` compares BetterReflection with PHP's own reflection:

```
HidesTheOriginal::testRuns(): PHP says private, BetterReflection says public
KeepsTheAliasPublic::testAgain(): PHP says public, BetterReflection says private
```

It passes only when both visibilities are exactly PHP's; a method BetterReflection does not find is printed as `missing` and fails.

## Expected

The same visibility as PHP: a visibility-only adaptation (`testRuns as private;`) changes the method under its own name, an alias takes its own modifier, and an alias without one keeps the trait method's visibility.

## Effect in Intakt

The `intakt.testMethodSentence` PHPStan rule judges trait test methods by their visibility in the using class. `TraitAliasCollector` reads the visibility a class gives a trait method from the `use` block it visits instead of from BetterReflection, so this bug does not change its findings.

## Upstream status

- **Pinned versions:** still fails. `php upstream/phpstan-trait-alias-drops-visibility/reproduce.php` on `phpstan/phpstan` 2.3.7 prints the two lines above and exits with 1.
- **Pinned versions, analysis:** `phpstan analyse -l 2` (2.3.7) of the same classes plus `(new HidesTheOriginal())->testRuns();` and `(new KeepsTheAliasPublic())->testAgain();` reports `Call to private method testAgain() of class KeepsTheAliasPublic.` and nothing for `testRuns()`, which PHP stops with `Call to private method HidesTheOriginal::testRuns() from global scope`.
- **Development branch:** still fails on `phpstan/phpstan-src` `2.3.x` at 63e9202, 2026-11-28: a scratch clone of that commit (`composer install --no-plugins`, which skips only its patches for `composer/ca-bundle`, `jetbrains/phpstorm-stubs`, `nette/di` and `symfony/console`; `ondrejmirtes/better-reflection` 6.75.0.6 from source d435fe2), `reproduce.php` copied into it and run with its autoloader: the same two lines, exit 1. The built `phpstan/phpstan` 2.3.x-dev 6955c1d also fails the same way. `phpstan/phpstan-src` `2.3.x` still pins `ondrejmirtes/better-reflection` 6.75.0.6, the version 2.3.7 bundles, and the fork's `6.75.x` head (f95c617) holds no commit after that tag. `createMethodsFromTrait()` in `Roave/BetterReflection` `6.76.x` keeps the same one-modifier-per-method lookup.
- **Existing issue or pull request:** none for this case when the report was drafted (searched 2026-11-28); since 2026-12-11 Intakt's own filing, phpstan/phpstan#16010, is the issue for it. Related and closed: Roave/BetterReflection#663 (a single visibility change or alias ignored, fixed 2021), phpstan/phpstan#3465 and #6264 (one adaptation per `use`), phpstan/phpstan#12544 (calling the original name of an aliased method), Roave/BetterReflection#1460 (merged 2024-11-16: a method missing when several aliases are used). None covers a `use` that both changes the visibility of a method under its own name and aliases it.
- **Checked:** 2026-12-11, when filing: `phpstan analyse -l 2` with the 2.4.0 phar (PHP 8.4.27) reports only line 19, and `reproduce.php` against the 2.4.0 phar prints the two lines above and exits 1; the playground (https://phpstan.org/r/fa7d3e9f-e44a-4254-beec-d0f65bceece6) shows the same on PHP 7.2 to 8.6. No issue or pull request in `phpstan/phpstan` or `phpstan/phpstan-src` created since 2026-11-20 matches (`trait alias visibility`, `trait as private alias`, `createMethodsFromTrait`); `ondrejmirtes/BetterReflection` `6.75.x` head 2a3df3f (2026-12-03) adds no change to trait adaptations.
- **Rerun after filing:** 2026-12-13, `phpstan/phpstan` default branch `2.4.x` at f7c7e13 (the built 2.4.x-dev phar) and the newest release 2.4.0 (2026-12-04): `reproduce.php` in a scratch Composer project (`phpstan/phpstan` and `nikic/php-parser` ^5 only, never Intakt's `composer.json`) prints the two lines above and exits with 1 on both, under PHP 8.5.12 and 8.4.27. `phpstan/phpstan-src` `2.4.x` still pins `ondrejmirtes/better-reflection` 6.75.0.6. Searched for activity since 2026-12-10: issues in `phpstan/phpstan` and pull requests in `phpstan/phpstan-src`, `ondrejmirtes/BetterReflection` and `Roave/BetterReflection` (`trait alias visibility`, `createMethodsFromTrait`, `trait alias private`): only phpstan/phpstan#16010 itself, open, no replies; the commits of `phpstan/phpstan-src` `2.4.x` on `src/Reflection` since 2026-12-11: none touches trait adaptations.
- **Exact comparison:** 2026-12-23, `reproduce.php` compares the exact visibility; the runs in the lines above used an earlier version that printed `not public` where the script now prints `private`. At the locked `phpstan/phpstan` 2.4.1 (PHP 8.5.12) it still fails: it prints the two lines under "What happens" and exits with 1.
- **Duplicate search at drafting:** 2026-11-28, `phpstan/phpstan` default branch `2.3.x` at 6955c1d (`phpstan/phpstan-src` `2.3.x` at 63e9202) and the newest release 2.3.7. Searched: the existing `upstream/` folders (only `phpstan-clone-with-readonly-constructor-type`, another bug); pull requests, open, merged and closed, in `phpstan/phpstan-src`, `ondrejmirtes/BetterReflection` and `Roave/BetterReflection` (`trait alias visibility`, `createMethodsFromTrait`, `trait alias`, `trait visibility`, `trait`); the commits on `src/Reflection/ReflectionClass.php` of `ondrejmirtes/BetterReflection` `6.75.x` and `Roave/BetterReflection` `6.76.x`, and the 219 commits of `phpstan/phpstan-src` from 2.3.7 to `2.3.x` (none changes trait adaptations in reflection); the next release's notes: no release after 2.3.7 (2026-11-19) exists yet, so there are no notes for one, and PHPStan keeps no changelog or upgrade notes on the branch (the 2.3.7 release notes name no trait or BetterReflection change); issues, open and closed, in `phpstan/phpstan` (`trait alias visibility`, `createMethodsFromTrait`, `trait "as private"`, `trait alias "as protected"`) and `Roave/BetterReflection` (`trait alias visibility`, `trait alias modifier`, `createMethodsFromTrait`).
- **Pull requests and commits:** none found (checked 2026-12-13).
- **Preferred form and target branch:** a fix pull request to `ondrejmirtes/BetterReflection` on its default branch `6.75.x`, followed by a bump of the pin in `phpstan/phpstan-src` on its default branch `2.4.x`; otherwise an issue on `phpstan/phpstan`. Source: the `phpstan/phpstan` README ("PHPStan's source code open to pull requests lives at `phpstan/phpstan-src`"), the `phpstan/phpstan-src` README (issues go to `phpstan/phpstan`), and the fork's repository settings (issues disabled, pull requests accepted, default branch `6.75.x`). No fix was prepared, so the issue was filed on `phpstan/phpstan`; `ISSUE.md` holds it as filed.
- **Decision:** `filed as phpstan/phpstan#16010` ([link](https://github.com/phpstan/phpstan/issues/16010)) on 2026-12-11 with the owner's approval; `ISSUE.md` holds the filed text. Open, no replies (checked 2026-12-13).
- **State on 2026-12-28:** `phpstan/phpstan#16010` open, no replies. `Roave/BetterReflection#1605`, by another author, refers to it and is open (read on GitHub, #6200).
