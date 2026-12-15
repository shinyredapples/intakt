<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Mcp\Contract;

use Doctrine\DBAL\Connection;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Kernel;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\Doctrine\Types\UuidType;

// Covers nothing because the contract is a stored round as the running server reads it back: a row written before the rename and a row carrying the new name.
#[Group('persistence')]
#[CoversNothing]
final class StoredFixableByReadContractTest extends KernelTestCase
{
    private McpServerClient $client;

    private string $roundId;

    public function testTheRoundIsStoredWithOneLegacyBuilderRowAndOneDeveloperRow(): void
    {
        self::assertSame(['builder', 'developer'], $this->storedFixableBy());
    }

    public function testTheVerdictsToolReadsTheStoredBuilderAndTheStoredDeveloperAsTheDeveloper(): void
    {
        $answer = $this->client->call('tools/call', ['name' => 'review_verdicts', 'arguments' => ['roundId' => $this->roundId]], 3);

        self::assertFalse(McpServerClient::at($answer, 'result', 'isError'));
        self::assertSame('developer', McpServerClient::at($answer, 'result', 'structuredContent', 'verdicts', '0', 'verdict', 'findings', '0', 'fixable_by'));
        self::assertSame('developer', McpServerClient::at($answer, 'result', 'structuredContent', 'verdicts', '1', 'verdict', 'findings', '0', 'fixable_by'));
    }

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        self::assertInstanceOf(Kernel::class, $kernel);
        $fixture = new RoundFixture(self::getContainer());
        $round = $fixture->start(2);
        $this->roundId = $round->id()->toRfc4122();
        $verdict = new Verdict(Decision::Changes, [new Finding('A', Severity::P2, null, null, null, 'Text of A.', FixableBy::Developer, false, null, null)], [], []);

        foreach ($fixture->bus->messages as $message) {
            $fixture->deliver($message, new VerdictPerRole(['Look at part 1.' => $verdict, 'Look at part 2.' => $verdict]));
        }

        $this->storeTheFirstRowWithTheOldName();
        $this->client = new McpServerClient($kernel);
        $this->client->initialize('2025-11-25');
    }

    // Written by hand because every write now says developer, so the row an earlier release wrote has to be made.
    private function storeTheFirstRowWithTheOldName(): void
    {
        $this->connection()->executeStatement(
            "UPDATE round_reviewer SET verdict = REPLACE(verdict, '\"fixable_by\":\"developer\"', '\"fixable_by\":\"builder\"') WHERE round_id = :round AND panel_position = 0",
            ['round' => $this->roundId],
            ['round' => UuidType::NAME],
        );
    }

    /**
     * @return list<string>
     */
    private function storedFixableBy(): array
    {
        $verdicts = $this->connection()->fetchFirstColumn(
            'SELECT verdict FROM round_reviewer WHERE round_id = :round ORDER BY panel_position',
            ['round' => $this->roundId],
            ['round' => UuidType::NAME],
        );

        return array_map(static fn (mixed $verdict): string => is_string($verdict) && 1 === preg_match('/"fixable_by":"(\w+)"/', $verdict, $match) ? $match[1] : '', $verdicts);
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
