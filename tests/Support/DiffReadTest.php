<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(DiffRead::class)]
final class DiffReadTest extends TestCase
{
    #[TestWith(['SELECT r0_.id, r0_.diff AS diff_1 FROM review_round r0_'])]
    #[TestWith(['SELECT "DIFF" FROM review_round'])]
    #[TestWith(['SELECT * FROM review_round WHERE id = ?'])]
    #[TestWith(['select * from "review_round"'])]
    #[TestWith(['SELECT r.* FROM review_round r WHERE r.id IN (?, ?)'])]
    #[TestWith(['SELECT "r".* FROM review_round "r"'])]
    #[TestWith(['SELECT l.id, r.* FROM ledger_event l JOIN review_round r ON r.id = l.subject'])]
    #[TestWith(['SELECT *, 1 AS one FROM review_round'])]
    #[TestWith(["SELECT *\nFROM review_round"])]
    public function testAQueryThatSelectsTheDiffOrEveryColumnOfAStoredRoundReadsADiff(string $sql): void
    {
        self::assertTrue(DiffRead::isMadeBy($sql));
    }

    #[TestWith(['SELECT r0_.id, r0_.state, r0_.change_ref FROM review_round r0_'])]
    #[TestWith(['SELECT COUNT(*) FROM review_round'])]
    #[TestWith(['SELECT COUNT( * ) FROM review_round'])]
    #[TestWith(['SELECT * FROM ledger_event WHERE kind IN (?, ?)'])]
    #[TestWith(['SELECT id, round_number * 2 AS twice FROM review_round'])]
    #[TestWith(['SELECT id FROM review_round_difference'])]
    public function testAQueryThatSelectsNamedColumnsOtherThanTheDiffReadsNoDiff(string $sql): void
    {
        self::assertFalse(DiffRead::isMadeBy($sql));
    }
}
