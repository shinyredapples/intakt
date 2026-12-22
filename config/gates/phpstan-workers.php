<?php

declare(strict_types=1);

use Intakt\Gates\PhpStanWorkers;

$workers = PhpStanWorkers::fromEnvironment();

// Because an absent setting leaves PHPStan's own worker choice untouched.
return null === $workers ? [] : ['parameters' => ['parallel' => ['maximumNumberOfProcesses' => $workers]]];
