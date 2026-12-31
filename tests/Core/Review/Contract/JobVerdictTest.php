<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\JobVerdict;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobVerdict::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(Finding::class)]
final class JobVerdictTest extends TestCase
{
    public function testAnUnreadCliDissentStaysChangesWithoutAProof(): void
    {
        $dissent = $this->dissent();

        $counted = new JobVerdict($dissent, false, [], null)->counted($dissent, Provider::ClaudeCode);

        self::assertSame([Decision::Changes, null], [$counted->verdict, $counted->proof()]);
    }

    public function testAReadCliDissentCarriesTheProofAnApprovalWouldGet(): void
    {
        $dissent = $this->dissent();

        $counted = new JobVerdict($dissent, true, [], null)->counted($dissent, Provider::ClaudeCode);

        self::assertSame([Decision::Changes, ApprovalProof::CheckoutRead], [$counted->verdict, $counted->proof()]);
    }

    public function testAReadCliDissentWithAP1CarriesAProofBecauseItsFindingsMayBeSetAside(): void
    {
        $dissent = new Verdict(Decision::Changes, [new Finding('F1', Severity::P1, 'src/A.php', 3, null, 'Broken.', FixableBy::Developer, false, null, null)], [], []);

        $counted = new JobVerdict($dissent, true, [], null)->counted($dissent, Provider::ClaudeCode);

        self::assertSame(ApprovalProof::CheckoutRead, $counted->proof());
    }

    private function dissent(): Verdict
    {
        return new Verdict(Decision::Changes, [new Finding('F1', Severity::P2, 'src/A.php', 3, null, 'Broken.', FixableBy::Developer, false, 'A task requirement.', null)], [], []);
    }
}
