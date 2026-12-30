<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

// Outside tests/Gates on purpose: the gate tests pin the whole matrix, but a workflow without the part that runs them would run no such test.
#[CoversNothing]
final class CheckJobPartsTest extends TestCase
{
    public function testTheWorkflowKeepsThePartThatRunsTheGateTests(): void
    {
        /** @var array{jobs: array{check: array{strategy: array{matrix: array{part: list<string>}}}}} $workflow */
        $workflow = Yaml::parseFile(__DIR__.'/../../../.github/workflows/ci.yml');

        self::assertContains('gate-tests', $workflow['jobs']['check']['strategy']['matrix']['part']);
    }
}
