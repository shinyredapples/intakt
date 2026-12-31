<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\GitHubForge\Infrastructure\GitHubGateSteps;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

// Outside tests/Gates on purpose: the gate tests pin the same, but a workflow that no longer runs them would run no such test.
#[CoversNothing]
final class CheckJobPartsTest extends TestCase
{
    public function testTheWorkflowStillRunsTheGateTests(): void
    {
        /** @var array{jobs: array{check: array{strategy: array{fail-fast: bool, matrix: array{part: list<string>}}, steps: list<array{name?: string, run?: string}>}}} $workflow */
        $workflow = Yaml::parseFile(__DIR__.'/../../../.github/workflows/ci.yml');
        $check = $workflow['jobs']['check'];
        $gates = array_find($check['steps'], static fn (array $step): bool => 'Run the gates' === ($step['name'] ?? null));

        self::assertSame(['fail-fast' => false, 'matrix' => ['part' => ['check', 'static', 'gate-tests']]], $check['strategy']);
        self::assertSame($check['strategy']['matrix']['part'], GitHubGateSteps::JOBS);
        self::assertStringContainsString("\n  gate-tests) set -- \"$@\" --only=tests --tests=gates ;;\n", $gates['run'] ?? '');
    }
}
