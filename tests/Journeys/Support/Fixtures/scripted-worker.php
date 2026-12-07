<?php

declare(strict_types=1);

use Intakt\Tests\Journeys\Support\MonotonicSeconds;
use Intakt\Tests\Journeys\Support\ScriptDirectory;
use Intakt\Tests\Journeys\Support\ScriptedCall;
use Symfony\Component\Clock\MonotonicClock;

require dirname(__DIR__, 4).'/vendor/autoload.php';

// A consumer worker's model call without a weight, recorded in the script directory as ScriptedHttpClient records it: "first" calls at once, "late" calls only once the first call ended or can no longer end because the journey holds the calls, the latest a second worker can take its message.
$arguments = is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [];
$directory = is_string($arguments[1] ?? null) ? $arguments[1] : '';
$role = $arguments[2] ?? '';
$clock = new MonotonicClock();
$scripts = new ScriptDirectory($directory, $clock);
// Thirty seconds, so a fixture whose journey never releases it still ends within the order test.
$until = MonotonicSeconds::now() + 30.0;
$first = static fn (): ?ScriptedCall => $scripts->calls()[0] ?? null;
$canStillEnd = static fn (): bool => !$first() instanceof ScriptedCall || !$scripts->isHeld();

while ('late' === $role && MonotonicSeconds::now() < $until && null === $first()?->endedAt && $canStillEnd()) {
    $clock->sleep(0.05);
}

$call = $scripts->callStarted();

while ($scripts->isHeld() && MonotonicSeconds::now() < $until) {
    $clock->sleep(0.05);
}

$scripts->callEnded($call);
