<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KindsOfReworks::class)]
final class KindsOfReworksTest extends TestCase
{
    public function testAHeadThatIsSentBackIsASentBackRework(): void
    {
        $kinds = $this->kinds([7], true)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::SentBackRework], $kinds);
    }

    public function testAHeadThatIsNotSentBackIsOtherWork(): void
    {
        $kinds = $this->kinds([7], false)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::Other], $kinds);
    }

    public function testNothingIsReadWhenNoTaskHasAPullRequest(): void
    {
        $changes = $this->createMock(OpenChanges::class);
        $changes->expects(self::never())->method('listOpen');

        self::assertSame([], new KindsOfReworks($changes, $this->createStub(SentBackHeads::class))->of('app', []));
    }

    public function testAPullRequestTheForgeDoesNotListFailsTheReadInsteadOfCountingAsOtherWork(): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->kinds([8], true)->of('app', [3 => $this->pull(7)]);
    }

    /**
     * @param list<int> $open
     */
    private function kinds(array $open, bool $sentBack): KindsOfReworks
    {
        $changes = $this->createStub(OpenChanges::class);
        $changes->method('listOpen')->willReturn(OpenChangeListing::listed(array_map(static fn (int $number): OpenChange => new OpenChange(new ChangeId('https://github.com/acme/app/pull/'.$number), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-11-10T10:00:00Z')), $open), null));
        $heads = $this->createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturn($sentBack);

        return new KindsOfReworks($changes, $heads);
    }

    private function pull(int $number): BranchPullRequest
    {
        return new BranchPullRequest($number, 'feat/3-x', 'ana', new DateTimeImmutable('2026-11-10T10:00:00Z'), '');
    }
}
