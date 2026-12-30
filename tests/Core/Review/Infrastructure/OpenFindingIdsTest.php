<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictUnreadable;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFindingIds::class)]
#[CoversClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(VerdictUnreadable::class)]
final class OpenFindingIdsTest extends TestCase
{
    public function testAResolvedIdThatWasClosedAlreadyIsDroppedAndTheRestOfTheVerdictCounts(): void
    {
        $new = $this->finding('x1');
        $answer = new Verdict(Decision::Changes, [$new], [new ResolvedFinding('F1'), new ResolvedFinding('F2')], [new FollowUpNote('Rename the cart.')]);

        $checked = $this->checked($answer);

        self::assertEquals(new Verdict(Decision::Changes, [$new], [new ResolvedFinding('F2')], [new FollowUpNote('Rename the cart.')]), $checked);
    }

    public function testARepeatOfAClosedIdKeepsItsIdSoTheLedgerOpensItAgain(): void
    {
        $repeat = $this->finding('F1', true);

        self::assertEquals([$repeat], $this->checked(new Verdict(Decision::Changes, [$repeat], [], []))->findings);
    }

    /**
     * @param list<string> $resolved
     */
    #[DataProvider('idsAVerdictMayNotName')]
    public function testAnIdNeverIssuedAndAnIdUnderBothAreRefused(?string $repeated, array $resolved, string $reason): void
    {
        $findings = null === $repeated ? [] : [$this->finding($repeated, true)];

        $this->expectException(VerdictUnreadable::class);
        $this->expectExceptionMessageIsOrContains($reason);

        $this->checked(new Verdict(Decision::Changes, $findings, array_map(static fn (string $id): ResolvedFinding => new ResolvedFinding($id), $resolved), []));
    }

    /**
     * @return iterable<string, array{?string, list<string>, string}>
     */
    public static function idsAVerdictMayNotName(): iterable
    {
        yield 'resolves an id never issued' => [null, ['F9'], 'the verdict names ids that were not open: F9.'];
        yield 'repeats an id never issued' => ['F9', [], 'the verdict names ids that were not open: F9.'];
        yield 'resolves an id never issued beside a closed one' => [null, ['F1', 'F9'], 'the verdict names ids that were not open: F9.'];
        yield 'names a closed id under both' => ['F1', ['F1'], 'the verdict marks ids both resolved and repeat: F1.'];
        yield 'names an open id under both' => ['F2', ['F2'], 'the verdict marks ids both resolved and repeat: F2.'];
    }

    private function finding(string $id, bool $repeat = false): Finding
    {
        return new Finding($id, Severity::P2, 'src/Cart.php', 3, null, 'The discount is lost.', FixableBy::Developer, $repeat, 'Storytelling', null);
    }

    // F2 open and F1 closed, because the rule differs only in what it does with the closed one.
    private function checked(Verdict $verdict): Verdict
    {
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', 'Add a cart.', 'diff'), [$this->finding('F2')], 3, closed: [$this->finding('F1')]);

        return new OpenFindingIds()->checkedAgainst($brief, $verdict);
    }
}
