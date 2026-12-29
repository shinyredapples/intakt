<?php

declare(strict_types=1);

// Run from the repository root: php upstream/phpstan-trait-alias-qualifier-case/reproduce.php

use PHPStan\BetterReflection\BetterReflection;
use PHPStan\BetterReflection\Reflector\DefaultReflector;
use PHPStan\BetterReflection\SourceLocator\Type\StringSourceLocator;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$code = <<<'PHP'
    <?php
    trait Leaf
    {
        protected function go(): void {}
    }
    class ExactCase
    {
        use Leaf { Leaf::go as protected tryGo; }
    }
    class OtherCaseQualifier
    {
        use Leaf { LEAF::go as protected tryGo; }
    }
    class OtherCaseUse
    {
        use LEAF { go as protected tryGo; }
    }
    PHP;

eval(substr($code, 5));

$betterReflection = new BetterReflection();
$reflector = new DefaultReflector(new StringSourceLocator($code, $betterReflection->astLocator()));
$answer = static fn (bool $found): string => $found ? 'found' : 'missing';
$failed = false;

foreach (['ExactCase', 'OtherCaseQualifier', 'OtherCaseUse'] as $class) {
    $php = method_exists($class, 'tryGo');
    $better = $reflector->reflectClass($class)->hasMethod('tryGo');
    $failed = $failed || $php !== $better;

    printf("%s::tryGo(): PHP says %s, BetterReflection says %s\n", $class, $answer($php), $answer($better));
}

if ($failed) {
    exit(1);
}

echo 'REPRODUCTION PASSES', PHP_EOL;
