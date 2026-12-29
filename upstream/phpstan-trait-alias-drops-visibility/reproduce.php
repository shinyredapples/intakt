<?php

declare(strict_types=1);

// Run from the repository root: php upstream/phpstan-trait-alias-drops-visibility/reproduce.php

use PHPStan\BetterReflection\BetterReflection;
use PHPStan\BetterReflection\Reflector\DefaultReflector;
use PHPStan\BetterReflection\SourceLocator\Type\StringSourceLocator;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$code = <<<'PHP'
    <?php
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
    PHP;

eval(substr($code, 5));

$betterReflection = new BetterReflection();
$reflector = new DefaultReflector(new StringSourceLocator($code, $betterReflection->astLocator()));
$visibility = static fn (?object $method): string => match (true) {
    null === $method => 'missing',
    $method->isPrivate() => 'private',
    $method->isProtected() => 'protected',
    default => 'public',
};
$failed = false;

foreach (['HidesTheOriginal' => 'testRuns', 'KeepsTheAliasPublic' => 'testAgain'] as $class => $method) {
    $php = $visibility(new ReflectionMethod($class, $method));
    $better = $visibility($reflector->reflectClass($class)->getMethod($method));
    $failed = $failed || $php !== $better;

    printf("%s::%s(): PHP says %s, BetterReflection says %s\n", $class, $method, $php, $better);
}

if ($failed) {
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
