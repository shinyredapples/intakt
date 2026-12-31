<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Contract\FloorHit;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Review\UseCase\PublishVerdict\HeadRequest;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OwnerAskText::class)]
#[CoversClass(ProtectedChanges::class)]
#[UsesClass(HeadRequest::class)]
#[UsesClass(FloorHit::class)]
final class OwnerAskTextTest extends TestCase
{
    public function testPathsThatRedactAlikeNeverShareAFloorInARequest(): void
    {
        $names = array_map(static fn (string $part): string => 'keys/ghp_'.str_repeat($part, 6), ['a1B2c3', 'd4E5f6', 'g7H8i9']);
        $changes = ProtectedChanges::touching(new Paths(...$names))->onFloors(new FloorHit($names[0], [ApprovalFloor::ApprovalSystem]), new FloorHit($names[1], [ApprovalFloor::Permissions]));
        $text = new OwnerAskText(new HeldCredentialRedactor(new Redaction(), new HeldCredentials([])));

        [$request] = [...$text->ofVerdict(new HeadRequest(new CommitId(str_repeat('a', 40))), $changes, [])];

        self::assertStringEndsWith("Protected paths:\n- approval system floor: <code>keys/&#91;redacted&#93;</code>\n- secrets and permissions floor: <code>keys/&#91;redacted&#93;</code>\n- <code>keys/&#91;redacted&#93;</code>", $request);
    }
}
