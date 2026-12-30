<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class PersistenceEnginesTest extends SandboxTestCase
{
    private const string SCRIPT = __DIR__.'/../../.github/ci/persistence-engines.sh';

    // A barrier, because wall-clock times prove nothing: each fake engine waits until all three started, so a serial run times out.
    private const string FAKE_DOCKER = <<<'BASH'
        #!/usr/bin/env bash
        arguments=("$@")
        while [ "$#" -gt 0 ]; do
          if [ "$1" = --network ]; then network=$2; fi
          shift
        done
        printf '%s\n' "${arguments[@]}" > "$MARKS/arguments.$network"
        : > "$MARKS/start.$network"
        for _ in $(seq 1 100); do [ "$(ls "$MARKS" | grep -c '^start\.')" -ge 3 ] && break; sleep 0.1; done
        [ "$(ls "$MARKS" | grep -c '^start\.')" -ge 3 ] || { echo "not all engines started"; exit 99; }
        if [ -f "$MARKS/fail.$network" ]; then : > "$MARKS/end.$network"; exit "$(cat "$MARKS/fail.$network")"; fi
        if [ -f "$MARKS/first-to-end" ]; then
          for _ in $(seq 1 100); do [ -f "$MARKS/end.$(cat "$MARKS/first-to-end")" ] && break; sleep 0.1; done
        fi
        echo "tests ran on $network"
        : > "$MARKS/end.$network"
        exit 0
        BASH;

    public function testEveryEngineRunsAtOnceAndAllPassingSucceeds(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();

        $result = $this->runEngines($sandbox);

        self::assertTrue($result->succeeded(), $result->output.$result->errors);
        foreach (['one', 'two', 'three'] as $network) {
            self::assertStringContainsString("::group::persistence on {$network}, registry.example/db/{$network}:1 (exit 0)\ntests ran on {$network}\n::endgroup::", $result->output);
        }
        self::assertStringNotContainsString('not all engines started', $result->output);
    }

    public function testAFailingEngineFailsTheStepWithItsExitCodeWhileTheOthersFinish(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();
        $sandbox->write('marks/fail.two', '3');
        $sandbox->write('marks/first-to-end', 'two');

        $result = $this->runEngines($sandbox);

        self::assertSame(1, $result->exitCode, $result->output.$result->errors);
        self::assertStringContainsString('::group::persistence on two, registry.example/db/two:1 (exit 3)', $result->output);
        self::assertStringContainsString('::error::persistence on two failed (exit 3)', $result->output);
        self::assertStringContainsString('::group::persistence on one, registry.example/db/one:1 (exit 0)', $result->output);
        self::assertStringContainsString('::group::persistence on three, registry.example/db/three:1 (exit 0)', $result->output);
        self::assertFileExists($sandbox->root.'/marks/end.one');
        self::assertFileExists($sandbox->root.'/marks/end.three');
    }

    public function testEveryEngineRunsThePartItWasGiven(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();

        $this->runEngines($sandbox);

        foreach (['one' => '1/1', 'two' => '1/2', 'three' => '2/2'] as $network => $part) {
            $arguments = explode("\n", trim((string) file_get_contents($sandbox->root.'/marks/arguments.'.$network)));
            self::assertSame(['.github/ci/persistence-part.sh', $part], array_slice($arguments, -2));
        }
    }

    // No locked package carries a checksum, so an engine that could write to Composer's cache could plant an archive the others install.
    public function testEveryEngineReadsTheOneRestoredComposerCacheReadOnly(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();

        $result = $this->runEngines($sandbox);

        self::assertTrue($result->succeeded(), $result->output.$result->errors);
        foreach (['one', 'two', 'three'] as $network) {
            $arguments = explode("\n", trim((string) file_get_contents($sandbox->root.'/marks/arguments.'.$network)));
            self::assertContains($sandbox->root.'/temp/composer-cache:/composer-cache:ro', $arguments);
            self::assertContains('COMPOSER_CACHE_DIR=/composer-cache', $arguments);
            self::assertContains('COMPOSER_CACHE_READ_ONLY=1', $arguments);
            self::assertNotContains('intakt-composer-cache:/composer-cache:ro', $arguments);
        }
        clearstatcache();
        self::assertSame(0o755, fileperms($sandbox->root.'/temp/composer-cache') & 0o777);
    }

    public function testACallWithoutTheComposerCacheFailsBeforeAnyEngineRuns(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();

        $result = $sandbox->runScript(
            'set -eo pipefail; PATH="$PWD/bin:$PATH" '.escapeshellarg(self::SCRIPT).' "one|registry.example/db/one:1|one|sqlite:///one|1/1"',
            ['CI_IMAGE' => 'intakt-ci:test', 'GITHUB_WORKSPACE' => $sandbox->root, 'MARKS' => $sandbox->root.'/marks'],
        );

        self::assertNotSame(0, $result->exitCode, $result->output.$result->errors);
        self::assertStringContainsString('COMPOSER_CACHE must name the restored Composer cache directory', $result->errors);
        self::assertFileDoesNotExist($sandbox->root.'/marks/start.one');
    }

    public function testACallWithoutEnginesFailsInsteadOfPassingSilently(): void
    {
        $sandbox = $this->sandboxWithFakeDocker();

        $result = $sandbox->runScript(
            'set -eo pipefail; PATH="$PWD/bin:$PATH" '.escapeshellarg(self::SCRIPT),
            ['CI_IMAGE' => 'intakt-ci:test', 'GITHUB_WORKSPACE' => $sandbox->root, 'MARKS' => $sandbox->root.'/marks'],
        );

        self::assertSame(2, $result->exitCode, $result->output.$result->errors);
        self::assertStringContainsString('::error::no persistence engine given', $result->output);
    }

    private function sandboxWithFakeDocker(): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('bin/docker', self::FAKE_DOCKER);
        chmod($sandbox->root.'/bin/docker', 0o755);
        $sandbox->write('marks/.keep', '');

        return $sandbox;
    }

    // The runner's shell options (bash -e, pipefail; under -e a failing engine once lost its exit code), umask 077 so the script sets the cache mode.
    private function runEngines(Sandbox $sandbox): ProcessResult
    {
        return $sandbox->runScript(
            'set -eo pipefail; umask 077; PATH="$PWD/bin:$PATH" '.escapeshellarg(self::SCRIPT)
            .' "one|registry.example/db/one:1|one|sqlite:///one|1/1" "two|registry.example/db/two:1|two|sqlite:///two|1/2"'
            .' "three|registry.example/db/three:1|three|sqlite:///three|2/2"',
            ['CI_IMAGE' => 'intakt-ci:test', 'GITHUB_WORKSPACE' => $sandbox->root, 'MARKS' => $sandbox->root.'/marks', 'COMPOSER_CACHE' => $sandbox->root.'/temp/composer-cache'],
        );
    }
}
