Repository: `phpstan/phpstan`
Template: Bug report
Title: Trait alias is not found when the `use` block names the trait in another case
Status: draft, not filed. Before filing, run the snippet on the playground and put its link under "Code snippet that reproduces the problem".

### Bug report

Class and trait names are case-insensitive in PHP. When the qualifier in a `use` block spells the trait in another case than its declaration, PHPStan does not find the alias:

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

PHP runs this without an error. `phpstan analyse -l 2` reports:

```
  19     Call to an undefined method OtherCase::tryGo().
         🪪  method.notFound
```

`use LEAF { go as protected tryGo; }`, without a qualifier, misses the alias too.

A custom rule or collector sees the two sides disagree: PHPStan visits the alias as an `InClassMethodNode`, but `$classReflection->getNativeReflection()->getMethod('tryGo')` throws `ReflectionException: Method OtherCase::tryGo() does not exist`.

The cause is in the bundled BetterReflection (`ondrejmirtes/better-reflection` 6.75.0.6): `ReflectionClass::createMethodsFromTrait()` keys the used traits by their declared name, but looks an alias up by the trait name as the `use` block writes it. `getTraitAliases()` has the same lookup. Comparing both names in lower case finds the alias.

Reproduced with PHPStan 2.3.7, 2.4.1 and 2.4.x-dev (88b163d) on PHP 8.5.12.

### Code snippet that reproduces the problem

(playground link)

### Expected output

No errors.

### Did PHPStan help you today? Did it make you happy in any way?

Yes: it checks every pull request of our project, and our custom rules lean on its reflection, which is how this case turned up.
