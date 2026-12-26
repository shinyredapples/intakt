<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\JsonNode;
use Intakt\Plugin\PhpGate\Contract\PhpGateSteps;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(CheckCommand::class)]
final class PrePushCheckGatesTest extends SandboxTestCase
{
    // On an empty tree, because which gates run does not depend on what they find there, and there none of them has much to read.
    public function testThePrePushCheckLeavesOutTheTestsGateAlone(): void
    {
        $sandbox = $this->emptySandbox();
        $everyGate = array_map(static fn (JsonNode $gate): string => $gate->text(), JsonNode::parse($sandbox->run('php', dirname(__DIR__, 2).'/bin/check', '--static-gates')->output)?->get('order')->items() ?? []);

        $run = $sandbox->check(...array_slice(explode(' ', PhpGateSteps::CHECK), 1));

        self::assertContains('tests', $everyGate);
        self::assertEqualsCanonicalizing(array_values(array_diff($everyGate, ['tests'])), $this->gatesThatRan($run));
    }

    /**
     * @return list<string>
     */
    private function gatesThatRan(CheckRun $run): array
    {
        $names = array_map(static fn (string $line): string => JsonNode::parse($line)?->get('gate')->text() ?? '', $run->lines());

        return array_values(array_filter($names, static fn (string $name): bool => '' !== $name));
    }
}
