<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingKind;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\ResolvedFinding;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\FindingStatus;
use Intakt\Core\Review\Domain\GoalpostRule;
use Intakt\Core\Review\Domain\TrackedFinding;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\ExampleFences;
use Intakt\Core\Review\Infrastructure\MissingCallerClaims;
use Intakt\Core\Review\Infrastructure\OpenFindingIds;
use Intakt\Core\Review\Infrastructure\ProductionCallers;
use Intakt\Core\Review\Infrastructure\ScopedFindings;
use Intakt\Core\Review\Infrastructure\SuccessorDecisions;
use Intakt\Tests\Core\Git\TemporaryRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ScopedFindings::class)]
#[CoversClass(MissingCallerClaims::class)]
#[CoversClass(SuccessorDecisions::class)]
#[CoversClass(ProductionCallers::class)]
#[CoversClass(OpenFindingIds::class)]
#[CoversClass(ExampleFences::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(GoalpostRule::class)]
#[UsesClass(TrackedFinding::class)]
#[UsesClass(Finding::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ChangeUnderReview::class)]
final class ScopedFindingsTest extends TestCase
{
    private const string TASK = "Add the total.\n\n## Maintainer decisions (2026-12-13)\n\n1. The production caller of `Cart::total` moves to #12.\n";

    private const string UNLINKED = "Add the total.\n\n## Maintainer decisions (2026-12-13)\n\n1. The production caller of `Cart::total` comes later.\n";

    private const string DECLARED = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1,2 +1,3 @@\n final class Cart\n+    public function total(): int { return 0; }\n }\n";

    public function testAMovedClaimTheDiffLeavesUncalledStaysOutOfScope(): void
    {
        self::assertCount(1, $this->outOfScope(self::TASK, self::DECLARED, $this->claim('Cart::total')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tasksThatMoveTheCaller(): iterable
    {
        yield 'a deferred caller' => ["## Decisions\n\n1. The caller of Cart::total is deferred to #12.\n"];
        yield 'the symbol with an arrow' => ["## Decisions\n\n- The caller of `Cart->total()` goes to #12.\n"];
        yield 'the fixed sentence second in its item' => ["## Decisions\n\n1. The total sums every line. The caller of `Cart::total` moves to #12.\n"];
        yield 'a fenced example before the decision' => ["## Decisions\n\n```\n1. An example.\n```\n\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a longer closing fence' => ["## Decisions\n\n```\n1. An example.\n   `````\n\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a longer tilde closing fence' => ["## Decisions\n\n~~~~\n1. An example.\n~~~~~~~ \n\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a thematic break' => ["## Decisions\n\n---\n\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a fence closed under two list markers on one line' => ["## Decisions\n\n- - ```\n    1. An example.\n    ```\n\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a fence closed four spaces in under an empty marker it continues' => ["## Decisions\n\n-\n  ```\n  1. An example.\n    ```\n\n  1. The caller of `Cart::total` moves to #12.\n"];
    }

    #[DataProvider('tasksThatMoveTheCaller')]
    public function testADecisionThatMovesTheCallerToTheSuccessorKeepsTheClaimOutOfScope(string $task): void
    {
        self::assertCount(1, $this->outOfScope($task, self::DECLARED, $this->claim('Cart::total')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tasksThatMoveNothing(): iterable
    {
        yield 'a successor named outside the decisions' => ["Add the total. Waits for #12.\n\n## Decisions\n\n1. The production caller of `Cart::total` comes later.\n"];
        yield 'the successor in another decision than the symbol' => ["## Decisions\n\n1. The caller of `Cart::total` comes later.\n2. The rounding moves to #12.\n"];
        yield 'a decision that names no issue number' => ["## Decisions\n\n- The caller of `Cart::total` moves to a later issue.\n"];
        yield 'the symbol only as part of a longer name' => ["## Decisions\n\n1. The caller of `Cart::totalTax` moves to #12.\n"];
        yield 'a decisions section that ended at the next heading' => ["## Decisions\n\n1. Keep the rounding.\n\n## Notes\n\nThe caller of `Cart::total` moves to #12.\n"];
        yield 'no decisions section at all' => ["Add the total. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision that keeps the work here' => ["## Decisions\n\n1. Keep the caller of Cart::total in this change, as required by #12.\n"];
        yield 'a decision that names the issue without moving anything' => ["## Decisions\n\n1. The caller of Cart::total is required by #12.\n"];
        yield 'a decision that does not move it' => ["## Decisions\n\n1. The caller of `Cart::total` does not move to #12.\n"];
        yield 'the same method of another class' => ["## Decisions\n\n1. The production caller of `Invoice::total` moves to #12.\n"];
        yield 'the bare method name' => ["## Decisions\n\n1. The production caller of `total()` moves to #12.\n"];
        yield 'the symbol moved without its caller' => ["## Decisions\n\n1. The rounding of `Cart::total` moves to #12.\n"];
        yield 'the caller kept here while another symbol moves' => ["## Decisions\n\n1. The caller of Cart::total belongs here. The caller of Invoice::total moves to #12.\n"];
        yield 'the caller in one sentence and the transfer in the next' => ["## Decisions\n\n1. The caller of Cart::total is wired later. The rounding moves to #12.\n"];
        yield 'another symbol in the moving sentence' => ["## Decisions\n\n1. The callers of Cart::total and Invoice::total move to #12.\n"];
        yield 'the symbol only after the transfer' => ["## Decisions\n\n1. The caller moves to #12, unlike Cart::total.\n"];
        yield 'the caller kept while something else in the sentence moves' => ["## Decisions\n\n1. The caller of Cart::total is required now, but rounding moves to #12.\n"];
        yield 'the transfer followed by a condition' => ["## Decisions\n\n1. The caller of Cart::total moves to #12 unless checkout needs it first.\n"];
        yield 'the wiring into a caller' => ["## Decisions\n\n- Wiring `Cart->total()` into checkout goes to #12.\n"];
        yield 'the possessive caller' => ["## Decisions\n\n1. `Cart::total`'s caller moves to #12.\n"];
        yield 'the call sites' => ["## Decisions\n\n1. The call sites of Cart::total move to #12.\n"];
        yield 'a decision only inside a fenced example' => ["## Decisions\n\n```markdown\n1. The caller of `Cart::total` moves to #12.\n```\n"];
        yield 'a decision inside a fence left open' => ["## Decisions\n\n~~~\n1. The caller of `Cart::total` moves to #12.\n"];
        yield 'a decision after a four-space indented marker inside the example' => ["## Decisions\n\n```\n    ```\n1. The caller of `Cart::total` moves to #12.\n```\n"];
        yield 'a decision after a tab indented marker inside the example' => ["## Decisions\n\n```\n\t```\n1. The caller of `Cart::total` moves to #12.\n```\n"];
        yield 'a decision inside a fence that follows an indented marker' => ["## Decisions\n\n    ```\n\n````\n1. The caller of `Cart::total` moves to #12.\n````\n"];
        yield 'a decision inside a fence under a two-digit item' => ["## Decisions\n\n10. Example:\n\n    ```\n    1. The caller of `Cart::total` moves to #12.\n    ```\n"];
        yield 'a decision inside a fence under a nested bullet' => ["## Decisions\n\n- Outer:\n  - Example:\n\n    ```\n    1. The caller of `Cart::total` moves to #12.\n    ```\n"];
        yield 'a decision after a longer closing fence under an item still inside it' => ["## Decisions\n\n10. Example:\n\n    ```\n        ````\n    1. The caller of `Cart::total` moves to #12.\n    ```\n"];
        yield 'a decision after a four-space marker once an empty item ended' => ["## Decisions\n\n-\n\n  ```\n    ```\n1. The caller of `Cart::total` moves to #12.\n  ```\n"];
        yield 'a decision after a shorter marker inside the example' => ["## Decisions\n\n````\n```\n1. The caller of `Cart::total` moves to #12.\n````\n"];
        yield 'a decision after a marker of the other character' => ["## Decisions\n\n```\n~~~\n1. The caller of `Cart::total` moves to #12.\n```\n"];
        yield 'a decision after a marker followed by text' => ["## Decisions\n\n```\n``` text\n1. The caller of `Cart::total` moves to #12.\n```\n"];
        yield 'a decision inside a fence after a backtick line with a backtick in its info string' => ["## Decisions\n\n```foo`bar\n\n````\n1. The caller of `Cart::total` moves to #12.\n````\n"];
        yield 'a decision inside a tilde fence with a backtick in its info string' => ["## Decisions\n\n~~~foo`bar\n1. The caller of `Cart::total` moves to #12.\n~~~\n"];
        yield 'a decision inside a fence opened after two list markers on one line' => ["## Decisions\n\n- - ```\n    1. The caller of `Cart::total` moves to #12.\n    ```\n"];
        yield 'a decision inside a fence after a thematic break' => ["## Decisions\n\n---\n\n  ```\n1. The caller of `Cart::total` moves to #12.\n  ```\n"];
        yield 'a decision inside a fence after a spaced thematic break' => ["## Decisions\n\n- - -\n\n  ```\n1. The caller of `Cart::total` moves to #12.\n  ```\n"];
        yield 'a decision inside a fence under an empty item marker with trailing blanks' => ["## Decisions\n\n10.   \n    ```\n    1. The caller of `Cart::total` moves to #12.\n    ```\n"];
        yield 'a decision inside a fence with an opener longer than a regex quantifier allows' => ["## Decisions\n\n".str_repeat('`', 65536)."\n1. The caller of `Cart::total` moves to #12.\n".str_repeat('`', 65536)."\n"];
        yield 'a namespace the claim does not name' => ["## Decisions\n\n1. The caller of `Sales\\Cart::total` moves to #12.\n"];
    }

    public function testADecisionForTheClaimsOwnNamespaceKeepsItOutOfScope(): void
    {
        $task = "## Decisions\n\n1. The caller of `\\Sales\\Cart::total` moves to #12.\n";

        self::assertCount(1, $this->outOfScope($task, self::DECLARED, $this->claim('Sales\Cart::total')));
    }

    public function testADecisionForAnotherNamespaceMovesNothingOfTheClaim(): void
    {
        $task = "## Decisions\n\n1. The caller of `Sales\\Cart::total` moves to #12.\n";

        self::assertSame([], $this->outOfScope($task, self::DECLARED, $this->claim('Billing\Cart::total')));
    }

    public function testAnotherSuccessorThanThePreviousRoundNamedEndsTheException(): void
    {
        $previous = new ChangeUnderReview('alpha', self::TASK, self::DECLARED);

        self::assertSame([], new ScopedFindings()->outOfScope(new ChangeUnderReview('alpha', str_replace('#12', '#13', self::TASK), self::DECLARED), [$this->claim('Cart::total')], $previous));
    }

    public function testTheSuccessorThePreviousRoundNamedKeepsTheException(): void
    {
        $previous = new ChangeUnderReview('alpha', self::TASK, self::DECLARED);

        self::assertCount(1, new ScopedFindings()->outOfScope(new ChangeUnderReview('alpha', self::TASK, self::DECLARED), [$this->claim('Cart::total')], $previous));
    }

    public function testAPreviousRoundWithoutASuccessorLetsTheNewDecisionHold(): void
    {
        $previous = new ChangeUnderReview('alpha', self::UNLINKED, self::DECLARED);

        self::assertCount(1, new ScopedFindings()->outOfScope(new ChangeUnderReview('alpha', self::TASK, self::DECLARED), [$this->claim('Cart::total')], $previous));
    }

    public function testThePreviousRoundIsTheLatestOneBeforeTheGivenNumber(): void
    {
        $earlier = [1 => new ChangeUnderReview('alpha', 'one', ''), 2 => new ChangeUnderReview('alpha', 'two', ''), 3 => new ChangeUnderReview('alpha', 'three', '')];

        self::assertSame('two', new ScopedFindings()->previousOf($earlier, 3)?->task);
    }

    public function testOnlyTheRoundsP3RepeatsOfAHeldClaimAreMovedClaims(): void
    {
        $lowered = $this->claim('Cart::total')->withId('F2')->withSeverity(Severity::P3);
        $blocking = $this->claim('Cart::total')->withId('F3');
        $other = new Finding('F4', Severity::P3, 'src/Cart.php', 2, 'Cart::count', 'Nothing calls Cart::count.', FixableBy::Builder, false, 'No overengineering', null);

        $ids = new ScopedFindings()->movedClaimIdsOf([$this->claim('Cart::total')->withId('F1')], [$lowered, $blocking, $other]);

        self::assertSame(['F2'], $ids);
    }

    #[DataProvider('tasksThatMoveNothing')]
    public function testATaskWhoseDecisionsMoveNothingKeepsTheClaim(string $task): void
    {
        self::assertSame([], $this->outOfScope($task, self::DECLARED, $this->claim('Cart::total')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function addedCallers(): iterable
    {
        yield 'a method call' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        return \$cart->total();\n"];
        yield 'a call in a new file' => ["diff --git a/src/Pay.php b/src/Pay.php\nnew file mode 100644\n--- /dev/null\n+++ b/src/Pay.php\n@@ -0,0 +1 @@\n+\$sum = \$cart->total();\n"];
        yield 'a callable reference' => ["diff --git a/config/services.php b/config/services.php\n--- a/config/services.php\n+++ b/config/services.php\n@@ -1 +1,2 @@\n x\n+    'total' => [Cart::class, 'total'],\n"];
        yield 'a call in the second hunk of a long comment whose delimiters go' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -3,7 +3,6 @@ final class Pay\n {\n     public function pay(): int\n     {\n-        /*\n         \$a = 1;\n         \$b = 2;\n         \$c = 3;\n@@ -11,7 +10,6 @@ final class Pay\n         \$e = \$cart->total();\n         \$f = 6;\n         \$g = 7;\n-        */\n         return 0;\n     }\n }\n"];
        yield 'a call in the first hunk of a long comment whose delimiters go' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -3,7 +3,6 @@ final class Pay\n {\n     public function pay(): int\n     {\n-        /*\n         \$a = \$cart->total();\n         \$b = 2;\n         \$c = 3;\n@@ -11,7 +10,6 @@ final class Pay\n         \$e = 5;\n         \$f = 6;\n         \$g = 7;\n-        */\n         return 0;\n     }\n }\n"];
        yield 'a call in a diff without file headers' => ["@@ -1 +1,2 @@\n x\n+\$cart->total();\n"];
        yield 'a same-name method that forwards to it' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+    public function total(): int { return \$this->cart->total(); }\n"];
        yield 'a call after a closed block comment' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        /* the sum */ return \$cart->total();\n"];
        yield 'a call after a quoted hash' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        return sprintf('#%d', \$cart->total());\n"];
        yield 'a call after a quoted double slash' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        return \"//\".\$cart->total();\n"];
        yield 'a call after a quoted block comment opener' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        return '/*'.\$cart->total();\n"];
        yield 'a multiplication continued on the next line' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,3 @@\n x\n+        return \$quantity\n+            * \$cart->total();\n"];
        yield 'a docblock line whose opener the hunk does not show' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+     * @see Cart::total()\n"];
        yield 'a call after a block comment the hunk leaves open' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,3 @@\n     /* the sum\n+        \$cart->total();\n"];
        yield 'a call on a line that leaves a quote open' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        it's \$cart->total() # here\n"];
        yield 'a call in capital letters' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        return \$cart->TOTAL();\n"];
        yield 'an added receiver whose call is on a context line' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,2 +1,2 @@\n-        return \$quote\n+        return \$cart\n             ->total();\n"];
        yield 'a template whose comment syntax PHP reads otherwise' => ["diff --git a/templates/cart.html.twig b/templates/cart.html.twig\n--- a/templates/cart.html.twig\n+++ b/templates/cart.html.twig\n@@ -1 +1,2 @@\n x\n+{# sum #} {{ cart.total }}\n"];
        yield 'a production file whose name ends in test' => ["diff --git a/src/Latest.php b/src/Latest.php\n--- a/src/Latest.php\n+++ b/src/Latest.php\n@@ -1 +1,2 @@\n x\n+        return \$cart->total();\n"];
        yield 'a production folder named docs' => ["diff --git a/src/Cart/docs/Pay.php b/src/Cart/docs/Pay.php\n--- a/src/Cart/docs/Pay.php\n+++ b/src/Cart/docs/Pay.php\n@@ -1 +1,2 @@\n x\n+        return \$cart->total();\n"];
        yield 'a context-line call whose block comment delimiters the hunk deletes' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,4 +1,2 @@\n x\n-        /*\n         return \$cart->total();\n-        */\n"];
        yield 'a context-line call whose docblock delimiters the hunk deletes' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,4 +1,2 @@\n         \$sum = 0;\n-        /**\n         \$sum = \$cart->total();\n-         */\n"];
    }

    #[DataProvider('addedCallers')]
    public function testAProductionCallerTheDiffAddsEndsTheException(string $caller): void
    {
        self::assertSame([], $this->outOfScope(self::TASK, self::DECLARED.$caller, $this->claim('Cart::total')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesThatCallNothing(): iterable
    {
        yield 'a call in a test' => ["diff --git a/tests/CartTest.php b/tests/CartTest.php\n--- a/tests/CartTest.php\n+++ b/tests/CartTest.php\n@@ -1 +1,2 @@\n x\n+        self::assertSame(0, \$cart->total());\n"];
        yield 'a mention in the docs' => ["diff --git a/docs/cart.md b/docs/cart.md\n--- a/docs/cart.md\n+++ b/docs/cart.md\n@@ -1 +1,2 @@\n x\n+Call `total()` to read it.\n"];
        yield 'a comment' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        // total() is called by #12.\n"];
        yield 'a comment after code' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+        \$sum = 0; // total() comes in #12.\n"];
        yield 'a docblock line' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,2 +1,3 @@\n     /**\n+     * @see Cart::total()\n      */\n"];
        yield 'a removed call' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,2 +1 @@\n x\n-        return \$cart->total();\n"];
        yield 'a property of the same name' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+    private int \$total = 0;\n"];
        yield 'another declaration of the same name' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,2 @@\n x\n+    public function total(): int { return 0; }\n"];
        yield 'a declaration across two lines' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1 +1,3 @@\n x\n+    public function\n+        total(): int { return 0; }\n"];
        yield 'a test file under the tests folder' => ["diff --git a/tests/Unit/PayTest.php b/tests/Unit/PayTest.php\n--- a/tests/Unit/PayTest.php\n+++ b/tests/Unit/PayTest.php\n@@ -1 +1,2 @@\n x\n+        \$cart->total();\n"];
        yield 'a deletion beside a call that was already code' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,2 +1 @@\n-        \$sum = 0;\n         return \$cart->total();\n"];
        yield 'a deletion inside a comment that still holds the call' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,4 +1,3 @@\n         /*\n-         * the old sum\n         return \$cart->total();\n          */\n"];
        yield 'a line comment left once the block delimiters go' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,3 +1 @@\n-        /*\n         // total() is wired in #12.\n-        */\n"];
        yield 'a test whose block comment delimiters go' => ["diff --git a/tests/Unit/PayTest.php b/tests/Unit/PayTest.php\n--- a/tests/Unit/PayTest.php\n+++ b/tests/Unit/PayTest.php\n@@ -1,3 +1 @@\n-        /*\n         \$cart->total();\n-        */\n"];
        yield 'a declaration whose block comment delimiters go' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,3 +1 @@\n-    /*\n     public function total(): int { return 0; }\n-    */\n"];
        yield 'a call open docblocks hold on both sides across two hunks' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,4 +1,3 @@\n     /**\n-     * the old sum\n      * a\n      * b\n@@ -10,4 +9,3 @@\n      * d\n-     * e\n      * \$cart->total() is wired in #12.\n      */\n"];
        yield 'a call open block comments hold on both sides of one hunk' => ["diff --git a/src/Pay.php b/src/Pay.php\n--- a/src/Pay.php\n+++ b/src/Pay.php\n@@ -1,3 +1,2 @@\n-        \$sum = 0;\n         /*\n         return \$cart->total();\n"];
    }

    #[DataProvider('linesThatCallNothing')]
    public function testALineThatIsNoProductionCallerKeepsTheException(string $lines): void
    {
        self::assertCount(1, $this->outOfScope(self::TASK, self::DECLARED.$lines, $this->claim('Cart::total')));
    }

    public function testUncommentingALongCommentThatMentionsNoCallerKeepsTheException(): void
    {
        $code = "<?php\nfunction checkout(): int {\n%s".str_repeat("    \$sum = 1;\n", 7)."%s    return 0;\n}\n";

        $diff = $this->gitDiff(sprintf($code, "    /*\n", "    */\n"), sprintf($code, '', ''));

        self::assertCount(1, $this->outOfScope(self::TASK, self::DECLARED.$diff, $this->claim('Cart::total')));
    }

    public function testACallerUncoveredAboveABlockCommentTheHeadKeepsEndsTheException(): void
    {
        $code = "<?php\nfunction checkout(\$cart): void {\n%s    \$cart->total();\n    /*\n".str_repeat("    \$sum = 1;\n", 7)."%s    // */\n}\n";

        $diff = $this->gitDiff(sprintf($code, "    /*\n", "    */\n"), sprintf($code, '', ''));

        self::assertSame([], $this->outOfScope(self::TASK, self::DECLARED.$diff, $this->claim('Cart::total')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function wordingsOfAMissingCaller(): iterable
    {
        yield 'nothing calls it' => ['Nothing calls Cart::total.'];
        yield 'never called' => ['Cart::total is never called in production.'];
        yield 'no production caller' => ['Cart::total has no production caller.'];
        yield 'unused' => ['Cart::total is unused.'];
        yield 'in backticks with an arrow' => ['Nothing calls `Cart->total()`.'];
        yield 'no caller of it yet' => ['No production caller of Cart::total yet.'];
        yield 'unused at a line' => ['Cart::total is unused at line 2.'];
    }

    #[DataProvider('wordingsOfAMissingCaller')]
    public function testAMissingCallerInOtherWordsStaysOutOfScope(string $text): void
    {
        $finding = new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', $text, FixableBy::Builder, false, 'No overengineering', null);

        self::assertCount(1, $this->outOfScope(self::TASK, self::DECLARED, $finding));
    }

    /**
     * @return iterable<string, array{Finding}>
     */
    public static function findingsThatAreNoMissingCaller(): iterable
    {
        yield 'another rule' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing calls Cart::total.', FixableBy::Builder, false, 'Storytelling', null)];
        yield 'no word about calling' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total is a needless abstraction.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a call the symbol makes' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total calls an unnecessary adapter on every invocation.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'an unused parameter' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total has an unused parameter $discount.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a parameter that is unused' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'The $discount parameter of Cart::total is unused.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a tagged risk' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing calls Cart::total.', FixableBy::Builder, false, 'No overengineering', null, tags: [FindingTag::DataLoss])];
        yield 'no symbol' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, null, 'Nothing calls Cart::total.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'an object the symbol creates that is never used' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total creates a formatter that is never used.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the result of the symbol unused' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', "Cart::total's result is never used.", FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the same method of another class' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing calls Invoice::total.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'words between the symbol and the absence' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total in src/Cart.php is never called.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the output of the symbol unused' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total output is never used.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'another subject that is unused' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total exposes a formatter is unused.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the absence followed by a condition' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total is never called with a discount.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the result of the symbol as the subject' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'The result of Cart::total is unused.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'the output of the symbol never called' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'The output of Cart::total is never called.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a clause before the absence' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'The formatter it builds means nothing calls Cart::total.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'nothing calls something the symbol builds' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing calls the formatter Cart::total builds.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a defect in the sentence after the claim' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing calls Cart::total. It also drops the discount, so every customer is overcharged.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::TidyUp)];
        yield 'a leak in the sentence after the claim' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total is unused. Worse, it writes the API token to the log.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::TidyUp)];
        yield 'a defect in the sentence before the claim' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'It drops the discount. Nothing calls Cart::total.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'nothing uses it' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Nothing uses Cart::total.', FixableBy::Builder, false, 'No overengineering', null)];
        yield 'a missing caller in another fixed sentence' => [new Finding('F1', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total lacks a production caller.', FixableBy::Builder, false, 'No overengineering', null)];
    }

    #[DataProvider('findingsThatAreNoMissingCaller')]
    public function testAFindingThatIsNoMissingCallerClaimIsNeverOutOfScope(Finding $finding): void
    {
        self::assertSame([], $this->outOfScope(self::TASK, self::DECLARED, $finding));
    }

    public function testACallTheSymbolMakesKeepsItsSeverityWhileTheClaimIsOutOfScope(): void
    {
        $adapter = new Finding('x2', Severity::P2, 'src/Cart.php', 2, 'Cart::total', 'Cart::total calls an unnecessary adapter on every invocation.', FixableBy::Builder, false, 'No overengineering', null);

        $verdict = $this->counted($this->brief([$this->claim('Cart::total')]), $this->changes($adapter));

        self::assertSame(Severity::P2, $verdict->findings[0]->severity);
    }

    public function testTheSameSymbolWrittenAnotherWayMatchesTheRecordedClaim(): void
    {
        $verdict = $this->counted($this->brief([$this->claim('Cart::total')]), $this->changes($this->claim('\App\Cart->total()')));

        self::assertSame(Severity::P3, $verdict->findings[0]->severity);
    }

    public function testTheSameSymbolInAnotherFileIsNotMatched(): void
    {
        $elsewhere = new Finding('x1', Severity::P2, 'src/Other.php', 9, 'Cart::total', 'Nothing calls Cart::total.', FixableBy::Builder, false, 'No overengineering', null);

        $verdict = $this->counted($this->brief([$this->claim('Cart::total')]), $this->changes($elsewhere));

        self::assertSame(Severity::P2, $verdict->findings[0]->severity);
    }

    public function testARepeatOfTheOpenClaimResolvesItsIdAndStartsAgainAsNew(): void
    {
        $open = $this->claim('Cart::total')->withId('F1');

        $verdict = $this->counted($this->briefWith([$open], [$open]), $this->changes($this->repeated('F1')));

        self::assertSame([['F1'], false, Severity::P3], [$this->resolvedIds($verdict), $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAnOpenDefectRepeatedWithTheWordsOfAMovedClaimStaysOpenAndBlocking(): void
    {
        $defect = new Finding('F1', Severity::P2, 'src/Cart.php', 4, 'Cart::total', 'Cart::total drops the discount.', FixableBy::Builder, false, 'No overengineering', null, kind: FindingKind::Logic);
        $moved = $this->claim('Cart::total')->withId('F2');

        $verdict = $this->counted($this->briefWith([$defect, $moved], [$moved]), $this->changes($this->repeated('F1')));

        self::assertSame([[], true, Severity::P2], [$this->resolvedIds($verdict), $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testARepeatTheVerdictAlsoResolvesStaysARepeatForTheIdCheckToRefuse(): void
    {
        $open = $this->claim('Cart::total')->withId('F1');
        $answer = new Verdict(Decision::Changes, [$this->repeated('F1')], [new ResolvedFinding('F1')], []);

        $verdict = $this->counted($this->briefWith([$open], [$open]), $answer);

        self::assertSame([1, true], [count($verdict->resolved), $verdict->findings[0]->repeat]);
    }

    public function testARepeatOfAnIdThatWasNotOpenStaysARepeatForTheIdCheckToRefuse(): void
    {
        $verdict = $this->counted($this->brief([$this->claim('Cart::total')]), $this->changes($this->repeated('F7')));

        self::assertSame([[], true], [$verdict->resolved, $verdict->findings[0]->repeat]);
    }

    public function testARepeatOfAClosedFindingKeepsTheSeverityTheLedgerHolds(): void
    {
        $verdict = $this->counted($this->briefClosing($this->finding('F1', Severity::P1)), $this->changes($this->finding('F1', Severity::P3)));

        self::assertSame([[], true, Severity::P1], [$verdict->resolved, $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testARepeatOfAClosedClaimStillOutOfScopeStartsAgainAsAP3WithoutResolvingItsId(): void
    {
        $verdict = $this->counted($this->briefClosing($this->claim('Cart::total')->withId('F1'), scoped: [$this->claim('Cart::total')]), $this->changes($this->repeated('F1')));

        self::assertSame([[], false, Severity::P3], [$verdict->resolved, $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAClosedDefectRepeatedWithTheWordsOfAMovedClaimStaysARepeatAndBlocking(): void
    {
        $verdict = $this->counted($this->briefClosing($this->finding('F1', Severity::P2), scoped: [$this->claim('Cart::total')]), $this->changes($this->repeated('F1')));

        self::assertSame([[], true, Severity::P2], [$verdict->resolved, $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAClosedRepeatTheScopeHeldAtP3CountsAtTheReviewersSeverityOnceTheScopeEnded(): void
    {
        $lowered = $this->claim('Cart::total')->withId('F2')->withSeverity(Severity::P3);
        $brief = new ReviewBrief(
            new ChangeUnderReview('alpha', self::UNLINKED, self::DECLARED),
            [],
            3,
            backInScope: [$lowered],
            closed: [$lowered],
        );

        $verdict = $this->counted($brief, $this->changes($this->repeated('F2')));

        self::assertSame([[], false, Severity::P2], [$verdict->resolved, $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAClosedP3TheScopeLoweredIsBackInScopeOnceTheLinkIsLost(): void
    {
        $history = [$this->tracked('F1', Severity::P2, 1)->resolved(), $this->tracked('F2', Severity::P3, 2)->resolved()];

        self::assertSame(['F2'], $this->backInScopeIds(self::UNLINKED, $history, [1 => self::TASK, 2 => self::TASK]));
    }

    public function testAnOpenRepeatTheScopeHeldAtP3CountsAtTheReviewersSeverityOnceTheScopeEnded(): void
    {
        $lowered = $this->claim('Cart::total')->withId('F2')->withSeverity(Severity::P3);
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', self::TASK, self::DECLARED), [$lowered], 3, backInScope: [$this->claim('Cart::total')->withId('F1'), $lowered]);

        $verdict = $this->counted($brief, $this->changes($this->repeated('F2')));

        self::assertSame([['F2'], false, Severity::P2], [$this->resolvedIds($verdict), $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAnOpenP3RepeatOutsideTheBriefsBackInScopeKeepsItsSeverity(): void
    {
        $graded = $this->claim('Cart::total')->withId('F2')->withSeverity(Severity::P3);
        $brief = new ReviewBrief(new ChangeUnderReview('alpha', self::UNLINKED, self::DECLARED), [$graded], 3);

        $verdict = $this->counted($brief, $this->changes($this->repeated('F2')));

        self::assertSame([[], true, Severity::P3], [$this->resolvedIds($verdict), $verdict->findings[0]->repeat, $verdict->findings[0]->severity]);
    }

    public function testAP3TheScopeLoweredWhenFirstRecordedIsBackInScopeOnceTheLinkIsLost(): void
    {
        $history = [$this->tracked('F1', Severity::P2, 1)->resolved(), $this->tracked('F2', Severity::P3, 2)];

        self::assertSame(['F2'], $this->backInScopeIds(self::UNLINKED, $history, [1 => self::TASK, 2 => self::TASK]));
    }

    public function testAP3TheScopeLoweredStaysOutOfBackInScopeWhileTheLinkHolds(): void
    {
        $history = [$this->tracked('F1', Severity::P2, 1)->resolved(), $this->tracked('F2', Severity::P3, 2)];

        self::assertSame([], $this->backInScopeIds(self::TASK, $history, [1 => self::TASK, 2 => self::TASK]));
    }

    public function testAP3RecordedBesideAResolvedBlockerWithoutAnySuccessorIsNeverBackInScope(): void
    {
        $history = [$this->tracked('F1', Severity::P2, 1)->resolved(), $this->tracked('F2', Severity::P3, 2)];

        self::assertSame([], $this->backInScopeIds(self::UNLINKED, $history, [1 => self::UNLINKED, 2 => self::UNLINKED]));
    }

    public function testANewClaimTheScopeLoweredAfterAReviewersOwnP3IsBackInScopeAlone(): void
    {
        $history = [$this->tracked('F1', Severity::P3, 1), $this->tracked('F2', Severity::P3, 2)];

        self::assertSame(['F2'], $this->backInScopeIds(self::UNLINKED, $history, [1 => self::TASK, 2 => self::TASK]));
    }

    public function testAP3WhoseFirstRoundIsNoLongerStoredKeepsItsSeverity(): void
    {
        $history = [$this->tracked('F1', Severity::P2, 1)->resolved(), $this->tracked('F2', Severity::P3, 2)];

        self::assertSame([], $this->backInScopeIds(self::UNLINKED, $history, [1 => self::TASK]));
    }

    public function testTheVendorCountsTheMovedClaimAsTheRoundStoresIt(): void
    {
        $verdict = new OpenFindingIds()->asTheRoundCounts($this->brief([$this->claim('Cart::total')]), $this->changes($this->claim('Cart::total')));

        self::assertTrue($verdict->mayCountAsApproval());
    }

    public function testTheVendorKeepsTheClaimWhenNoEarlierFindingIsOutOfScope(): void
    {
        $verdict = new OpenFindingIds()->asTheRoundCounts($this->brief([]), $this->changes($this->claim('Cart::total')));

        self::assertSame(Severity::P2, $verdict->findings[0]->severity);
    }

    // From git itself, so a long comment's deleted delimiters land in the two hunks git really writes.
    private function gitDiff(string $base, string $head): string
    {
        $repository = new TemporaryRepository();

        try {
            return $repository->diff($repository->commitFile('src/Checkout.php', $base), $repository->commitFile('src/Checkout.php', $head));
        } finally {
            $repository->remove();
        }
    }

    private function tracked(string $id, Severity $severity, int $round): TrackedFinding
    {
        return new TrackedFinding($id, $this->claim('Cart::total')->withSeverity($severity), [$round], FindingStatus::Open);
    }

    /**
     * @param list<TrackedFinding> $history
     * @param array<int, string>   $tasks
     *
     * @return list<string>
     */
    private function backInScopeIds(string $task, array $history, array $tasks): array
    {
        $earlier = array_map(static fn (string $earlierTask): ChangeUnderReview => new ChangeUnderReview('alpha', $earlierTask, self::DECLARED), $tasks);

        return array_map(static fn (Finding $finding): string => $finding->id, new ScopedFindings()->backInScope(new ChangeUnderReview('alpha', $task, self::DECLARED), $history, $earlier));
    }

    private function claim(string $symbol): Finding
    {
        return new Finding('x1', Severity::P2, 'src/Cart.php', 2, $symbol, 'No production code calls '.$symbol.'.', FixableBy::Builder, false, 'No overengineering', null);
    }

    /**
     * @return list<Finding>
     */
    private function outOfScope(string $task, string $diff, Finding $recorded): array
    {
        return new ScopedFindings()->outOfScope(new ChangeUnderReview('alpha', $task, $diff), [$recorded]);
    }

    /**
     * @param list<Finding> $scoped
     */
    private function brief(array $scoped): ReviewBrief
    {
        return $this->briefWith([], $scoped);
    }

    /**
     * @param list<Finding> $open
     * @param list<Finding> $scoped
     */
    private function briefWith(array $open, array $scoped): ReviewBrief
    {
        return new ReviewBrief(new ChangeUnderReview('alpha', self::TASK, self::DECLARED), $open, 2, scoped: $scoped);
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, 'src/Cart.php', 9, 'Cart::total', 'The total drops the discount.', FixableBy::Developer, true, null, null);
    }

    /**
     * @param list<Finding> $scoped
     */
    private function briefClosing(Finding $closed, array $scoped = []): ReviewBrief
    {
        return new ReviewBrief(
            new ChangeUnderReview('alpha', self::TASK, self::DECLARED),
            [],
            3,
            scoped: $scoped,
            closed: [$closed],
        );
    }

    private function changes(Finding $finding): Verdict
    {
        return new Verdict(Decision::Changes, [$finding], [], []);
    }

    private function counted(ReviewBrief $brief, Verdict $answer): Verdict
    {
        return new ScopedFindings()->counted($brief, $answer, new GoalpostRule());
    }

    private function repeated(string $id): Finding
    {
        return new Finding($id, Severity::P2, 'src/Cart.php', 7, 'Cart::total', 'No production code calls Cart::total yet.', FixableBy::Builder, true, 'No overengineering', null);
    }

    /**
     * @return list<string>
     */
    private function resolvedIds(Verdict $verdict): array
    {
        return array_map(static fn (ResolvedFinding $resolved): string => $resolved->id, $verdict->resolved);
    }
}
