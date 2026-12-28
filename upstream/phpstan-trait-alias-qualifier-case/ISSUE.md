Repository: `phpstan/phpstan`
Template: Bug report
Title: Trait alias is not found when the `use` block names the trait in another case
Status: filed as `phpstan/phpstan#16109` on 2026-12-28.

### Bug report

Class and trait names are case-insensitive in PHP. When a `use` block names the trait in a different case than its declaration, PHPStan does not find the alias:

```php
<?php declare(strict_types = 1);

trait Leaf
{
	protected function go(): void {}
}

class ExactCase
{
	use Leaf { Leaf::go as protected tryGo; }

	public function run(): void { $this->tryGo(); }
}

class OtherCase
{
	use Leaf { LEAF::go as protected tryGo; }

	public function run(): void { $this->tryGo(); }
}

(new ExactCase())->run();
(new OtherCase())->run();
```

PHP runs this without an error. PHPStan 2.4.1 reports on level 2:

```
19: Call to an undefined method OtherCase::tryGo().
```

`use LEAF { go as protected tryGo; }` gives the same error, next to the correct `trait.nameCase` one.

The cause is in BetterReflection: `ReflectionClass::createMethodsFromTrait()` and `getTraitAliases()` look up the trait by the name written in the `use` block, in an array keyed by the declared name. I sent a fix to the original library: `Roave/BetterReflection#1606`.

It does not apply cleanly to `ondrejmirtes/BetterReflection` `6.75.x`. There, lowercasing both names in the two lookups is enough: the aliases above are found, and `ReflectionClassTest` passes with the new test cases. I can send that as a pull request if you want it.

### Code snippet that reproduces the problem

https://phpstan.org/r/e5cdd414-dad5-4ef0-9d83-cda48aa9dce0

### Expected output

No errors.

### Did PHPStan help you today? Did it make you happy in any way?

Yes: it checks every pull request of our project, and our custom rules build on its reflection, which is how this case turned up.
