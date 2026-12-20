<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\MissingFileOrTestClaim;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(MissingFileOrTestClaim::class)]
#[UsesClass(Finding::class)]
#[UsesClass(SearchTarget::class)]
final class MissingFileOrTestClaimTest extends TestCase
{
    /**
     * @return iterable<string, array{SearchTargetKind, string, string}>
     */
    public static function plainAbsenceClaims(): iterable
    {
        yield 'a file that does not exist' => [SearchTargetKind::File, 'The file `src/Cart.php` does not exist.', 'src/Cart.php'];
        yield 'a path that is missing from the head' => [SearchTargetKind::File, '`src/Cart.php` is missing from the head.', 'src/Cart.php'];
        yield 'no such file named' => [SearchTargetKind::File, 'There is no file named src/Cart.php', 'src/Cart.php'];
        yield 'a test class that cannot be found' => [SearchTargetKind::Test, 'The test class `CartTest` cannot be found.', 'CartTest'];
        yield 'a test method that is missing' => [SearchTargetKind::Test, 'The test `CartTest::testSaves` is missing.', 'CartTest::testSaves'];
        yield 'no test called' => [SearchTargetKind::Test, 'There is no test called `testSaves`.', 'testSaves'];
    }

    #[DataProvider('plainAbsenceClaims')]
    public function testAPlainAbsenceClaimMatchesItsExactTarget(SearchTargetKind $kind, string $text, string $target): void
    {
        $claim = MissingFileOrTestClaim::of($this->finding($text, new SearchTarget($kind, $target)));

        self::assertEquals(new MissingFileOrTestClaim($kind, $target), $claim);
    }

    /**
     * @return iterable<string, array{SearchTargetKind, string, string}>
     */
    public static function claimsAnExistingTargetCannotRefute(): iterable
    {
        yield 'a consequence' => [SearchTargetKind::Test, 'The test `CartTest` is missing, so the guard is untested.', 'CartTest'];
        yield 'a second allegation' => [SearchTargetKind::File, 'The file `src/Cart.php` does not exist. The handler also skips authorization.', 'src/Cart.php'];
        yield 'a reported diagnostic' => [SearchTargetKind::File, 'PHPStan reports that `src/Cart.php` does not exist.', 'src/Cart.php'];
        yield 'a hypothetical' => [SearchTargetKind::File, 'If `src/Cart.php` does not exist the build fails.', 'src/Cart.php'];
        yield 'a missing implementation' => [SearchTargetKind::File, 'The file `src/Cart.php` is empty and does not exist in practice.', 'src/Cart.php'];
        yield 'another target than the search target' => [SearchTargetKind::File, 'The file `src/Order.php` does not exist.', 'src/Cart.php'];
        yield 'another letter case' => [SearchTargetKind::File, 'The file `src/cart.php` does not exist.', 'src/Cart.php'];
        yield 'a prefix of the target' => [SearchTargetKind::File, 'The file `src/Cart.phpx` does not exist.', 'src/Cart.php'];
        yield 'a question' => [SearchTargetKind::Test, 'Is the test `CartTest` missing?', 'CartTest'];
        yield 'a missing test file' => [SearchTargetKind::Test, 'The test file CartTest is missing.', 'CartTest'];
        yield 'a missing file named after the test' => [SearchTargetKind::Test, '`CartTest` test file does not exist.', 'CartTest'];
    }

    #[DataProvider('claimsAnExistingTargetCannotRefute')]
    public function testAClaimWithMoreThanTheAbsenceCannotBeRefutedByExistenceAlone(SearchTargetKind $kind, string $text, string $target): void
    {
        self::assertNull(MissingFileOrTestClaim::of($this->finding($text, new SearchTarget($kind, $target))));
    }

    public function testANameTargetIsNoFileOrTestClaim(): void
    {
        self::assertNull(MissingFileOrTestClaim::of($this->finding('The class `Cart` does not exist.', new SearchTarget(SearchTargetKind::Name, 'Cart'))));
    }

    public function testAFindingWithoutATargetIsNoClaim(): void
    {
        self::assertNull(MissingFileOrTestClaim::of($this->finding('The file `src/Cart.php` does not exist.', null)));
    }

    private function finding(string $text, ?SearchTarget $target): Finding
    {
        return new Finding('A', Severity::P1, 'src/Thing.php', 5, null, $text, FixableBy::Builder, false, null, null, search_target: $target);
    }
}
