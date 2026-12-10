<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\Infrastructure;

use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxErrors;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(SandboxErrors::class)]
final class SandboxErrorsTest extends TestCase
{
    // From the ready line, because the sandbox's setup before it is no step time to charge.
    public function testTheSecondsSinceReadyStartWithTheReadyLine(): void
    {
        $errors = new SandboxErrors(100);
        $errors->add("mount: warning\n");
        usleep(200_000);

        self::assertSame(0.0, $errors->secondsSinceReady());

        $errors->add("intakt probe sandbox ready\n");
        $seconds = $errors->secondsSinceReady();

        self::assertGreaterThanOrEqual(0.0, $seconds);
        self::assertLessThan(0.1, $seconds);
    }

    // Because the chunks a pipe hands over can cut the ready line anywhere, also right after the setup's lines.
    /**
     * @param list<string> $chunks
     */
    #[TestWith([["intakt probe sandbox ready\nfailed"]])]
    #[TestWith([["mount: warning\nintakt probe sandbox ready\nfailed"]])]
    #[TestWith([["mount: warning\nintakt probe", " sandbox ready\nfa", 'iled']])]
    #[TestWith([["mount: warning\n", "intakt probe sandbox ready\n", 'failed']])]
    #[TestWith([['mount: warning', "\nintakt probe sandbox ready", "\nfailed"]])]
    public function testTheReadyLineIsFoundAfterSetupLinesAndAcrossChunks(array $chunks): void
    {
        $errors = $this->read($chunks, 100);

        self::assertTrue($errors->started());
        self::assertSame('failed', $errors->output());
    }

    // A keep size of 0 would keep the whole stream, because substr() reads a length of -0 as no bound.
    #[TestWith([0])]
    #[TestWith([-1])]
    public function testAKeepSizeBelowOneByteIsRefused(int $keptBytes): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SandboxErrors($keptBytes);
    }

    // Only a line of its own is the ready line, so the same words inside a setup's message do not start the step.
    /**
     * @param list<string> $chunks
     */
    #[TestWith([["mount: intakt probe sandbox ready\n"]])]
    #[TestWith([["intakt probe sandbox ready later\n"]])]
    #[TestWith([['intakt probe sandbox ready']])]
    public function testTheReadyWordsInsideAnotherLineAreNoReadyLine(array $chunks): void
    {
        self::assertFalse($this->read($chunks, 100)->started());
    }

    public function testASandboxThatNeverStartedKeepsTheTailOfAllItWrote(): void
    {
        $errors = $this->read(['unshare: ', str_repeat('x', 50), "denied\n"], 10);

        self::assertFalse($errors->started());
        self::assertSame('xxxdenied', $errors->output());
    }

    public function testAStartedStepKeepsATailOfFixedSize(): void
    {
        $errors = $this->read(["intakt probe sandbox ready\n", str_repeat('x', 100000), 'end'], 10);

        self::assertSame('xxxxxxxend', $errors->output());
    }

    /**
     * @param list<string> $chunks
     */
    private function read(array $chunks, int $keptBytes): SandboxErrors
    {
        $errors = new SandboxErrors($keptBytes);

        foreach ($chunks as $chunk) {
            $errors->add($chunk);
        }

        return $errors;
    }
}
