<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;

#[CoversNothing]
final class PersistencePartTest extends SandboxTestCase
{
    private const string SCRIPT = __DIR__.'/../../.github/ci/persistence-part.sh';

    // Records the run in `ran`, because a part that wrongly starts must be told apart from one that fails first.
    private const string FAKE_PHPUNIT = <<<'BASH'
        #!/usr/bin/env bash
        if [ "$*" = '--group persistence --list-test-files' ]; then
          [ -f listing-fails ] && exit 4
          printf 'PHPUnit 13.5.5 by Sebastian Bergmann and contributors.\n\nAvailable test files:\n'
          cat listed
          exit 0
        fi
        [ "$3" = --log-junit ] && [ -f junit ] && cat junit > "$4"
        printf '%s\n' "$@" >> ran
        exit "$(cat code)"
        BASH;

    #[TestWith([1])]
    #[TestWith([2])]
    #[TestWith([3])]
    public function testThePartsTogetherRunEveryListedFileExactlyOnce(int $parts): void
    {
        $files = ['/tests/CTest.php', '/tests/ATest.php', '/tests/with space/BTest.php', '/tests/ETest.php', '/tests/DTest.php'];
        $ran = [];
        for ($part = 1; $part <= $parts; ++$part) {
            $sandbox = $this->sandboxListing($files);

            $result = $this->runPart($sandbox, $part.'/'.$parts);

            self::assertTrue($result->succeeded(), $result->output.$result->errors);
            $arguments = $this->ranIn($sandbox);
            self::assertSame(['--group', 'persistence', '--log-junit'], array_slice($arguments, 0, 3));
            $ran = [...$ran, ...array_slice($arguments, 4)];
        }

        sort($files);
        sort($ran);
        self::assertSame($files, $ran);
    }

    public function testThePartsAgreeWhenPhpUnitListsTheFilesInAnotherOrder(): void
    {
        $first = $this->sandboxListing(['/tests/ATest.php', '/tests/BTest.php', '/tests/CTest.php']);
        $second = $this->sandboxListing(['/tests/CTest.php', '/tests/ATest.php', '/tests/BTest.php']);

        $this->runPart($first, '1/2');
        $this->runPart($second, '2/2');

        self::assertSame(['/tests/ATest.php', '/tests/CTest.php'], array_slice($this->ranIn($first), 4));
        self::assertSame(['/tests/BTest.php'], array_slice($this->ranIn($second), 4));
    }

    public function testAFileListedTwiceRunsInOnePartOnly(): void
    {
        $files = ['/tests/ATest.php', '/tests/ATest.php', '/tests/BTest.php'];
        $first = $this->sandboxListing($files);
        $second = $this->sandboxListing($files);

        $this->runPart($first, '1/2');
        $this->runPart($second, '2/2');

        self::assertSame(['/tests/ATest.php'], array_slice($this->ranIn($first), 4));
        self::assertSame(['/tests/BTest.php'], array_slice($this->ranIn($second), 4));
    }

    public function testAFailingTestRunFailsThePart(): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);
        $sandbox->write('code', '3');

        self::assertSame(3, $this->runPart($sandbox, '1/1')->exitCode);
    }

    public function testAPartNamesItsSlowestFilesAlsoWhenATestFails(): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);
        $sandbox->write('code', '1');
        $sandbox->write('vendor/autoload.php', sprintf("<?php\n\nrequire '%s';\n", dirname(__DIR__, 2).'/vendor/autoload.php'));
        $root = (string) realpath($sandbox->root);
        $sandbox->write('junit', sprintf('<testsuites><testcase file="%1$s/tests/ATest.php" time="1.5"/><testcase file="%1$s/tests/BTest.php" time="4"/><testcase file="%1$s/tests/ATest.php" time="1"/></testsuites>', $root));

        $result = $this->runPart($sandbox, '1/1');

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString("slowest test files of part 1 of 1, in seconds:\n    4.0 tests/BTest.php\n    2.5 tests/ATest.php\n", $result->output);
    }

    public function testTimesThatCannotBeReadLeaveTheResultOfThePart(): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);

        $result = $this->runPart($sandbox, '1/1');

        self::assertSame(0, $result->exitCode);
        self::assertStringContainsString('the times could not be read', $result->output);
    }

    #[TestWith([0])]
    #[TestWith([3])]
    public function testATemporaryFileThatCannotBeMadeLeavesTheTestsAndTheirResult(int $code): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);
        $sandbox->write('code', (string) $code);
        $this->breakCommand($sandbox, 'mktemp');

        $result = $this->runPart($sandbox, '1/1');

        self::assertSame($code, $result->exitCode);
        self::assertSame(['--group', 'persistence', '/tests/ATest.php'], $this->ranIn($sandbox));
        self::assertStringNotContainsString('slowest test files', $result->output);
    }

    #[TestWith([0])]
    #[TestWith([3])]
    public function testATemporaryFileThatCannotBeRemovedLeavesTheResult(int $code): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);
        $sandbox->write('code', (string) $code);
        $this->breakCommand($sandbox, 'rm');

        self::assertSame($code, $this->runPart($sandbox, '1/1')->exitCode);
        self::assertFileExists($sandbox->root.'/called-rm');
    }

    public function testAFailedListingRunsNothingAndFails(): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);
        $sandbox->write('listing-fails', '');

        self::assertSame(4, $this->runPart($sandbox, '1/1')->exitCode);
        self::assertFileDoesNotExist($sandbox->root.'/ran');
    }

    public function testAPartWithoutAFileFailsInsteadOfRunningTheWholeGroup(): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php']);

        $result = $this->runPart($sandbox, '2/2');

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('::error::part 2 of 2 of the persistence group holds no test file (1 listed)', $result->output);
        self::assertFileDoesNotExist($sandbox->root.'/ran');
    }

    #[TestWith([''])]
    #[TestWith(['0/2'])]
    #[TestWith(['3/2'])]
    #[TestWith(['1'])]
    public function testAnUnknownPartFailsBeforeAnyTestRuns(string $part): void
    {
        $sandbox = $this->sandboxListing(['/tests/ATest.php', '/tests/BTest.php']);

        $result = $this->runPart($sandbox, $part);

        self::assertSame(2, $result->exitCode);
        self::assertStringContainsString('::error::no such part of the persistence group: ', $result->output);
        self::assertFileDoesNotExist($sandbox->root.'/ran');
    }

    /** @param list<string> $files */
    private function sandboxListing(array $files): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('vendor/bin/phpunit', self::FAKE_PHPUNIT);
        chmod($sandbox->root.'/vendor/bin/phpunit', 0o755);
        $sandbox->write('listed', implode('', array_map(static fn (string $file): string => ' - '.$file."\n", $files)));
        $sandbox->write('code', '0');

        return $sandbox;
    }

    private function runPart(Sandbox $sandbox, string $part): ProcessResult
    {
        return $sandbox->runScript('PATH="$PWD/bin:$PATH" '.escapeshellarg(self::SCRIPT).' '.escapeshellarg($part), []);
    }

    private function breakCommand(Sandbox $sandbox, string $command): void
    {
        $sandbox->write('bin/'.$command, "#!/bin/sh\n: > called-{$command}\nexit 1\n");
        chmod($sandbox->root.'/bin/'.$command, 0o755);
    }

    /** @return list<string> */
    private function ranIn(Sandbox $sandbox): array
    {
        return explode("\n", trim((string) file_get_contents($sandbox->root.'/ran')));
    }
}
