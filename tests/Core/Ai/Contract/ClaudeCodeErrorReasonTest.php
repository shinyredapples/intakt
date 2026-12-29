<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Contract;

use Intakt\Core\Ai\Contract\ClaudeCodeErrorReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClaudeCodeErrorReason::class)]
final class ClaudeCodeErrorReasonTest extends TestCase
{
    public function testTheTextOfAResultMarkedAsAnErrorIsItsReasonUnchanged(): void
    {
        self::assertSame(" Not logged in \n", ClaudeCodeErrorReason::in(true, " Not logged in \n"));
    }

    #[TestWith([false, 'The answer.'], 'an answer')]
    #[TestWith([null, 'The answer.'], 'no error flag')]
    #[TestWith(['true', 'The answer.'], 'an error flag that is text')]
    #[TestWith([1, 'The answer.'], 'an error flag that is a number')]
    #[TestWith([true, null], 'no text')]
    #[TestWith([true, ['text' => 'Not logged in']], 'a result that is no text')]
    #[TestWith([true, ''], 'an empty text')]
    #[TestWith([true, " \n\t"], 'a blank text')]
    public function testAResultWithoutATrueErrorFlagAndAWordOfTextGivesNoReason(mixed $isError, mixed $result): void
    {
        self::assertNull(ClaudeCodeErrorReason::in($isError, $result));
    }
}
