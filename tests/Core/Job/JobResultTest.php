<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobResult::class)]
#[UsesClass(EgressRefusal::class)]
#[UsesClass(JobEnd::class)]
#[UsesClass(JobOutput::class)]
final class JobResultTest extends TestCase
{
    public function testARefusedTunnelToTheTargetIsFound(): void
    {
        self::assertTrue($this->refusing(new EgressRefusal('CONNECT', 'auth.example:443'))->refusedATunnelTo('auth.example:443'));
    }

    public function testTheTargetsHostIsComparedWithoutCase(): void
    {
        self::assertTrue($this->refusing(new EgressRefusal('CONNECT', 'Auth.EXAMPLE:443'))->refusedATunnelTo('auth.example:443'));
    }

    /**
     * @return iterable<string, array{EgressRefusal}>
     */
    public static function refusalsOfNoTunnelToTheTarget(): iterable
    {
        yield 'another host' => [new EgressRefusal('CONNECT', 'outside.example:443')];
        yield 'another port' => [new EgressRefusal('CONNECT', 'auth.example:80')];
        yield 'a plain request' => [new EgressRefusal('GET', 'auth.example:443')];
        yield 'a longer target' => [new EgressRefusal('CONNECT', 'auth.example:4430')];
    }

    #[DataProvider('refusalsOfNoTunnelToTheTarget')]
    public function testAnyOtherRefusalIsNoRefusedTunnelToTheTarget(EgressRefusal $refusal): void
    {
        self::assertFalse($this->refusing($refusal)->refusedATunnelTo('auth.example:443'));
    }

    public function testAJobWithoutRefusalsRefusedNoTunnel(): void
    {
        self::assertFalse(new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput())->refusedATunnelTo('auth.example:443'));
    }

    private function refusing(EgressRefusal $refusal): JobResult
    {
        return new JobResult(new JobEnd(JobCause::Exited, 0), new JobOutput(), [], [new EgressRefusal('CONNECT', 'outside.example:443'), $refusal]);
    }
}
