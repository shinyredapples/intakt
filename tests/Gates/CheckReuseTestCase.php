<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GateSlots;
use Symfony\Component\Clock\NativeClock;

// Because each case runs several nested checks, the cases are split by theme into files of their own, which the test workers run side by side.
abstract class CheckReuseTestCase extends SandboxTestCase
{
    protected const string REUSED = '{"result":"pass","failed":[],"reused":true}';

    final protected function committedSandbox(string $readme): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', $readme);
        // Because a pass is kept only by a tree that ignores var/, and only by a run that did not have to create it.
        $sandbox->write('.gitignore', "/var/\n");
        mkdir($sandbox->root.'/var');
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();

        return $sandbox;
    }

    final protected function check(Sandbox $sandbox, string ...$arguments): CheckRun
    {
        return $sandbox->checkWith([GateSlots::VARIABLE => '1'], '--only=dashes', ...array_values($arguments));
    }

    // Because a file written in the second a run starts records no pass, the first run starts in the next second.
    final protected function waitForTheNextSecond(): void
    {
        $clock = new NativeClock();
        $clock->sleep(1.02 - (float) $clock->now()->format('0.u'));
    }
}
