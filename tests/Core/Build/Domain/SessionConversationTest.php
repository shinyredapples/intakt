<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\SessionConversation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(SessionConversation::class)]
final class SessionConversationTest extends TestCase
{
    public function testTheTextsAreReadInTheirOrder(): void
    {
        self::assertSame("One \"quoted\"\nline.\n\nTwo.", SessionConversation::fromHandedBack("\"One \\\"quoted\\\"\\nline.\"\n\"Two.\"\n"));
    }

    public function testASessionThatSaidNothingHasAnEmptyConversation(): void
    {
        self::assertSame('', SessionConversation::fromHandedBack(''));
    }

    #[TestWith([null], 'none handed back')]
    #[TestWith(["\"One.\"\nTwo.\n"], 'a line that is no JSON')]
    #[TestWith(["{\"text\":\"One.\"}\n"], 'a line that is no string')]
    public function testAConversationThatCannotBeReadSaysSo(?string $lines): void
    {
        self::assertSame(SessionConversation::UNREADABLE, SessionConversation::fromHandedBack($lines));
    }

    public function testAConversationAtTheBoundIsReadAndOneByteMoreIsNot(): void
    {
        $most = '"'.str_repeat('a', SessionConversation::MOST_BYTES - 3)."\"\n";

        self::assertSame(SessionConversation::MOST_BYTES - 3, strlen(SessionConversation::fromHandedBack($most)));
        self::assertSame(SessionConversation::UNREADABLE, SessionConversation::fromHandedBack($most."\n"));
    }
}
