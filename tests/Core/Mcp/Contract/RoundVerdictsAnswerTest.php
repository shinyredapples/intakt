<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Mcp\Contract;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Kernel;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

// Covers nothing because the contract is the verdicts tool's answer as an agent meets it through the running server.
#[Group('persistence')]
#[CoversNothing]
final class RoundVerdictsAnswerTest extends KernelTestCase
{
    public function testTheVerdictsToolAnswersWithResolvedAndFollowUpsAsListsOfStrings(): void
    {
        $kernel = self::bootKernel();
        self::assertInstanceOf(Kernel::class, $kernel);
        $fixture = new RoundFixture(self::getContainer());
        // An earlier round, because a verdict may resolve only an id the change's ledger gave.
        $fixture->start(1);
        $finding = new Finding('x1', Severity::P1, 'src/Cart.php', 2, null, 'The discount is lost.', FixableBy::Developer, false, 'Storytelling', null);
        $fixture->deliver($fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$finding], [], [])]));
        $round = $fixture->start(2);
        $verdict = new Verdict(Decision::Approve, [], [new ResolvedFinding('F1')], [new FollowUpNote('Cover an empty cart.')]);
        foreach (array_slice($fixture->bus->messages, 1) as $message) {
            $fixture->deliver($message, new VerdictPerRole(['Look at part 1.' => $verdict]));
        }

        $client = new McpServerClient($kernel);
        $client->initialize('2025-11-25');
        $answer = $client->call('tools/call', ['name' => 'review_verdicts', 'arguments' => ['roundId' => $round->id()->toRfc4122()]], 3);

        self::assertFalse(McpServerClient::at($answer, 'result', 'isError'));
        $answered = McpServerClient::at($answer, 'result', 'structuredContent', 'verdicts', '0', 'verdict');
        self::assertIsArray($answered);
        self::assertSame([['F1'], ['Cover an empty cart.']], [$answered['resolved'] ?? null, $answered['follow_ups'] ?? null]);
    }
}
