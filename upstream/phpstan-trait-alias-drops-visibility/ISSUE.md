Repository: `phpstan/phpstan`
Template: Bug report
Title: Trait method that one `use` block both makes private and aliases keeps the wrong visibility
Posted: 2026-12-11 as phpstan/phpstan#16010 (https://github.com/phpstan/phpstan/issues/16010); the text below is the body as filed.

### Bug report

When one `use` block changes the visibility of a trait method under its own name and also aliases it, PHPStan gives the method the wrong visibility:

- the method under its own name keeps the trait's visibility, so `testRuns as private;` is lost;
- an alias without a modifier takes the modifier of the other adaptation, so `testRuns as testAgain;` becomes private.

```php
<?php declare(strict_types = 1);

trait Checks
{
	public function testRuns(): void {}
}

class HidesTheOriginal
{
	use Checks { testRuns as private; testRuns as protected testHidden; }
}

class KeepsTheAliasPublic
{
	use Checks { testRuns as private; testRuns as testAgain; }
}

(new HidesTheOriginal())->testRuns();
(new KeepsTheAliasPublic())->testAgain();
```

`phpstan analyse -l 2` reports:

```
  19     Call to private method testAgain() of class KeepsTheAliasPublic.
         🪪  method.private
```

The cause seems to be in the bundled BetterReflection (`ondrejmirtes/better-reflection` 6.75.0.6): `ReflectionClass::createMethodsFromTrait()` keeps one modifier per trait method (`traitsData['modifiers']`) and applies it to every alias, while the method under its own name keeps the trait's modifiers once it has an alias. `Roave/BetterReflection` `6.76.x` has the same lookup.

Reproduced with PHPStan 2.4.0 and on the playground (PHP 7.2 to 8.6), PHP 8.4 locally.

### Code snippet that reproduces the problem

https://phpstan.org/r/fa7d3e9f-e44a-4254-beec-d0f65bceece6

### Expected output

The same visibility as PHP, which runs line 19 and stops at line 18 with `Call to private method HidesTheOriginal::testRuns() from global scope`:

```
  18     Call to private method testRuns() of class HidesTheOriginal.
```

and no error on line 19.

### Did PHPStan help you today? Did it make you happy in any way?

Yes: it checks every pull request of our project, and our custom rules lean on its reflection, which is how this case turned up.

