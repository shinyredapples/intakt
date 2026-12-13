<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\CommandShape;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\ContextReading;
use Intakt\Core\Build\Domain\ToolLabel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContextFigures::class)]
#[UsesClass(ContextReading::class)]
#[UsesClass(ToolLabel::class)]
#[UsesClass(CommandShape::class)]
final class ContextFiguresTest extends TestCase
{
    public function testFiguresInTheScriptsFormAreReadWithTheirLabels(): void
    {
        $context = ContextFigures::fromHandedBack("first_turn 32104\nresults 7 2500\nlargest 702 Bash vendor/bin/phpunit\nlargest 602 Bash bin/check\nlargest 500 Read -\nlargest 402 Bash git-diff\nlargest 200 other -\n");

        self::assertSame(
            [
                'reading' => 'read',
                'first_turn_tokens' => 32104,
                'tool_results' => 7,
                'tool_result_bytes' => 2500,
                'largest' => [
                    ['tool' => 'Bash', 'shape' => 'vendor/bin/phpunit', 'bytes' => 702],
                    ['tool' => 'Bash', 'shape' => 'bin/check', 'bytes' => 602],
                    ['tool' => 'Read', 'shape' => null, 'bytes' => 500],
                    ['tool' => 'Bash', 'shape' => 'git-diff', 'bytes' => 402],
                    ['tool' => 'other', 'shape' => null, 'bytes' => 200],
                ],
            ],
            $context->payload(),
        );
    }

    public function testASessionWithoutAFirstTurnOrToolResultsIsReadWithNoneOfEither(): void
    {
        self::assertSame(
            ['reading' => 'read', 'first_turn_tokens' => null, 'tool_results' => 0, 'tool_result_bytes' => 0, 'largest' => []],
            ContextFigures::fromHandedBack("first_turn -\nresults 0 0\n")->payload(),
        );
    }

    public function testFewerResultsThanTheLimitListEachOfThem(): void
    {
        self::assertSame(ContextReading::Read, ContextFigures::fromHandedBack("first_turn 1\nresults 2 30\nlargest 20 Grep -\nlargest 10 Edit -\n")->reading);
    }

    #[TestWith(['first_turn 1\nresults 1 9\nlargest 9 Bash SYNTHETIC_PRIVATE_COMMAND\n'], 'a shape outside the list')]
    #[TestWith(['first_turn 1\nresults 1 9\nlargest 9 Bash cat secret.txt\n'], 'a command with arguments')]
    #[TestWith(['first_turn 1\nresults 1 9\nlargest 9 mcp__private -\n'], 'a tool outside the list')]
    #[TestWith(['first_turn 1\nresults 1 9\nlargest 9 Read bin/check\n'], 'a shape on another tool than Bash')]
    #[TestWith(['first_turn 1\nresults 1 9\nlargest 9 Bash -\n'], 'a Bash call without a shape')]
    #[TestWith(['first_turn 1\nresults 2 9\nlargest 4 Read -\nlargest 5 Read -\n'], 'a list out of order')]
    #[TestWith(['first_turn 1\nresults 3 9\nlargest 5 Read -\nlargest 4 Read -\n'], 'fewer entries than results below the limit')]
    #[TestWith(['first_turn 1\nresults 1 9\nlargest 5 Read -\nlargest 4 Read -\n'], 'more entries than results')]
    #[TestWith(['first_turn 1\nresults 2 8\nlargest 5 Read -\nlargest 4 Read -\n'], 'entries larger than the total')]
    #[TestWith(['first_turn 1\nresults 6 9\nlargest 1 Read -\nlargest 1 Read -\nlargest 1 Read -\nlargest 1 Read -\nlargest 1 Read -\nlargest 1 Read -\n'], 'more entries than the limit')]
    #[TestWith(['first_turn 1\nresults 1 900\nlargest 4 Read -\n'], 'a total above the sum of all listed results')]
    #[TestWith(['first_turn 1\nresults 0 5\n'], 'bytes without any result')]
    #[TestWith(['first_turn 1\nresults 6 100\nlargest 9 Read -\nlargest 9 Read -\nlargest 9 Read -\nlargest 9 Read -\nlargest 9 Read -\n'], 'an omitted result larger than the smallest listed')]
    #[TestWith(['first_turn 1234567890123456\nresults 0 0\n'], 'a count of 16 digits')]
    #[TestWith(['first_turn 01\nresults 0 0\n'], 'a count with a leading zero')]
    #[TestWith(['first_turn 1\nresults 0 0'], 'a missing line end')]
    #[TestWith(['first_turn 1\nresults 0 0\nSYNTHETIC_PRIVATE_RESULT\n'], 'a line of text')]
    #[TestWith([''], 'an empty file')]
    public function testFiguresOutsideTheScriptsFormAreMalformed(string $escaped): void
    {
        $context = ContextFigures::fromHandedBack(stripcslashes($escaped));

        self::assertSame(['reading' => 'malformed'], $context->payload());
    }

    public function testFiguresPastTheByteLimitAreMalformedWithoutBeingMatched(): void
    {
        $text = "first_turn 1\nresults 0 0\n";

        self::assertSame(ContextReading::Read, ContextFigures::fromHandedBack($text)->reading);
        self::assertSame(ContextReading::Malformed, ContextFigures::fromHandedBack(str_pad($text, ContextFigures::MAX_BYTES + 1, "\n"))->reading);
    }
}
