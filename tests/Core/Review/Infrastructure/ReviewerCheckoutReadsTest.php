<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\DiffPaths;
use Intakt\Core\Review\Infrastructure\Repository\ReadFile;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(ReviewerAgent::class)]
#[CoversClass(ReviewerPrompt::class)]
#[UsesClass(DiffPaths::class)]
#[UsesClass(ReadFile::class)]
#[UsesClass(Paths::class)]
final class ReviewerCheckoutReadsTest extends WebTestCase
{
    private ScriptedReviewRun $run;

    public function testAnApprovalOfACutDiffCountsWhenEveryChangedFileWasReadThroughTheCheckout(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php', 'src/b.php');

        $verdict = $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertSame(Decision::Approve, $verdict->verdict);
    }

    public function testAnApprovalOfACutDiffEndsAsCutApprovalWhenAChangedFileWasNotRead(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php');

        $verdict = $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertSame([Decision::Blocked, Verdict::CUT_APPROVAL], [$verdict->verdict, $verdict->findings[0]->id]);
    }

    public function testAnApprovalOfACutDiffWhoseTaskWasCutTooEndsAsCutApprovalWhateverWasRead(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php', 'src/b.php');

        $verdict = $this->run->review(str_repeat('t', PromptCut::CEILING_BYTES + 1), [], ScriptedReviewRun::APPROVE);

        self::assertSame(Verdict::CUT_APPROVAL, $verdict->findings[0]->id);
    }

    public function testAnApprovalOfACutDiffFromAReviewerWithoutCheckoutReadsEndsAsCutApproval(): void
    {
        $verdict = $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertSame(Verdict::CUT_APPROVAL, $verdict->findings[0]->id);
    }

    public function testADissentOnACutDiffWhoseChangedFilesWereAllReadCanStillBeProved(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php', 'src/b.php');

        $verdict = $this->run->review('Add a cart.', [], VerdictDocument::fromTheDesign()->with('resolved', [])->withFinding('severity', 'P2')->json());

        self::assertSame(ApprovalProof::CheckoutRead, $verdict->provedBy(ApprovalProof::CheckoutRead)->proof());
    }

    public function testADissentOnACutDiffWithAChangedFileUnreadStaysMarkedAsCut(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php');

        $verdict = $this->run->review('Add a cart.', [], VerdictDocument::fromTheDesign()->with('resolved', [])->withFinding('severity', 'P2')->json());

        self::assertNull($verdict->provedBy(ApprovalProof::CheckoutRead)->proof());
    }

    public function testACodexReviewerIsToldThatACutDiffCanBeApprovedOnceEveryChangedFileIsRead(): void
    {
        $this->run->checkoutReads = new Paths();

        $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertStringContainsString(ReviewerPrompt::CUT_DIFF_APPROVAL_AFTER_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
    }

    public function testACodexReviewerWhoseTaskWasCutTooIsNotToldOfTheException(): void
    {
        $this->run->checkoutReads = new Paths();

        $this->run->review(str_repeat('t', PromptCut::CEILING_BYTES + 1), [], ScriptedReviewRun::APPROVE);

        self::assertStringNotContainsString(ReviewerPrompt::CUT_DIFF_APPROVAL_AFTER_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
    }

    public function testACodexReviewerOfAnUncutDiffIsNotToldOfTheException(): void
    {
        $this->run->checkoutReads = new Paths();
        $this->run->diff = 'diff --git a/src/a.php b/src/a.php';

        $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertStringNotContainsString(ReviewerPrompt::CUT_DIFF_APPROVAL_AFTER_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
    }

    public function testAnotherReviewerIsStillToldThatAnyCutApprovalIsRefused(): void
    {
        $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertStringContainsString(ReviewerPrompt::CUT_APPROVAL_REFUSED, $this->run->sent[0]);
        self::assertStringNotContainsString(ReviewerPrompt::CUT_APPROVAL_UNLESS_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
        self::assertStringNotContainsString(ReviewerPrompt::CUT_DIFF_APPROVAL_AFTER_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
    }

    public function testAnApprovalOfACutDiffEndsAsCutApprovalWhenAChangedFileIsTooLargeForOneReadToReturnWhole(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php', 'src/b.php');
        $this->run->fixture->write('src/a.php', str_repeat('x', 100_001));

        $verdict = $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertSame([Decision::Blocked, Verdict::CUT_APPROVAL], [$verdict->verdict, $verdict->findings[0]->id]);
    }

    public function testAnApprovalOfACutDiffCountsWhenAChangedFileIsExactlyAsLargeAsOneReadReturnsWhole(): void
    {
        $this->run->checkoutReads = new Paths('src/a.php', 'src/b.php');
        $this->run->fixture->write('src/a.php', str_repeat('x', 100_000));

        $verdict = $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertSame(Decision::Approve, $verdict->verdict);
    }

    public function testACodexReviewerIsGivenEveryChangedFileToReadIncludingOneThePromptLeftOut(): void
    {
        $this->run->checkoutReads = new Paths();

        $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertStringContainsString(substr(json_encode('["src/a.php","src/b.php"]', JSON_THROW_ON_ERROR), 1, -1), $this->run->sent[0]);
    }

    public function testACodexReviewerOfACutDiffIsGivenNoBlanketRefusalInItsInstructions(): void
    {
        $this->run->checkoutReads = new Paths();

        $this->run->review('Add a cart.', [], ScriptedReviewRun::APPROVE);

        self::assertStringContainsString(ReviewerPrompt::CUT_APPROVAL_UNLESS_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
        self::assertStringNotContainsString(ReviewerPrompt::CUT_APPROVAL_REFUSED, $this->run->sent[0]);
    }

    public function testACodexReviewerWhoseTaskWasCutTooKeepsTheBlanketRefusalInItsInstructions(): void
    {
        $this->run->checkoutReads = new Paths();

        $this->run->review(str_repeat('t', PromptCut::CEILING_BYTES + 1), [], ScriptedReviewRun::APPROVE);

        self::assertStringContainsString(ReviewerPrompt::CUT_APPROVAL_REFUSED, $this->run->sent[0]);
        self::assertStringNotContainsString(ReviewerPrompt::CUT_APPROVAL_UNLESS_EVERY_CHANGED_FILE_READ, $this->run->sent[0]);
    }

    protected function setUp(): void
    {
        $this->run = new ScriptedReviewRun(self::getContainer());
        // Two files, the second named only past the prompt's ceiling, so the prompt shows one of them.
        $this->run->diff = "diff --git a/src/a.php b/src/a.php\n--- a/src/a.php\n+++ b/src/a.php\n@@ -1 +1 @@\n".str_repeat('+x', PromptCut::CEILING_BYTES)."\ndiff --git a/src/b.php b/src/b.php\n--- a/src/b.php\n+++ b/src/b.php\n";
        // At the head and small, because a read counts only for a file the review server answers whole.
        $this->run->fixture->write('src/a.php', "<?php echo 1;\n");
        $this->run->fixture->write('src/b.php', "<?php echo 2;\n");
    }

    protected function tearDown(): void
    {
        $this->run->end();
    }
}
