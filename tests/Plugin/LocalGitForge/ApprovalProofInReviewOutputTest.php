<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Closure;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeReview;
use Intakt\Core\Review\Contract\ChangeReviewRequest;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Core\Review\UseCase\ReviewChange\ReviewChange;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Review\UseCase\RunReviewRound\RunReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\StoredFindings;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewOutput;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewOutputVerdict;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewReport;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\WorkerOnSleep;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

// A round reviewed through ReviewChange, the use case behind intakt:review, then printed as the command prints it, so each proof travels from the vendor's verdict through the ledger to the output.
#[Group('persistence')]
#[CoversClass(ReviewReport::class)]
#[CoversClass(ReviewOutputVerdict::class)]
#[CoversClass(RoundLedgerReading::class)]
#[CoversClass(StoredVerdicts::class)]
#[CoversClass(PanelVerdict::class)]
#[UsesClass(ReviewOutput::class)]
#[UsesClass(ReviewChange::class)]
#[UsesClass(ChangeReview::class)]
final class ApprovalProofInReviewOutputTest extends KernelTestCase
{
    private const string SCHEMA = __DIR__.'/../../../docs/user/review-output.schema.json';

    private RoundFixture $fixture;

    public function testAnApprovalThatReadTheCheckoutSaysSoInTheTextOutput(): void
    {
        $review = $this->reviewWith(ApprovalProof::CheckoutRead, ApprovalProof::ChangeCited);

        self::assertContains('standard reviewer: approve (read the checkout), 0 findings counted', $this->report()->asLines($review));
    }

    public function testAnApprovalThatCitedTheChangeSaysSoInTheTextOutput(): void
    {
        $review = $this->reviewWith(ApprovalProof::CheckoutRead, ApprovalProof::ChangeCited);

        self::assertContains('strong reviewer: approve (cited the change), 0 findings counted', $this->report()->asLines($review));
    }

    public function testEachProofHasItsOwnCodeInTheJsonOutput(): void
    {
        $review = $this->reviewWith(ApprovalProof::CheckoutRead, ApprovalProof::ChangeCited);

        self::assertSame(['standard' => 'checkout-read', 'strong' => 'change-cited'], $this->proofsInJson($review));
    }

    public function testAnApprovalWithoutAProofNamesNoneInTextOrJson(): void
    {
        $review = $this->reviewWith(null, null);

        self::assertContains('standard reviewer: approve, 0 findings counted', $this->report()->asLines($review));
        self::assertSame([], $this->proofsInJson($review));
    }

    public function testTheJsonOutputWithBothProofsValidatesAgainstTheDocumentedSchema(): void
    {
        $json = $this->report()->asJson($this->reviewWith(ApprovalProof::CheckoutRead, ApprovalProof::ChangeCited));

        self::assertSame([], $this->schemaErrors($json));
    }

    public function testTheSchemaRefusesAProofCodeItDoesNotName(): void
    {
        $document = json_decode($this->report()->asJson($this->reviewWith(ApprovalProof::CheckoutRead, null)), flags: JSON_THROW_ON_ERROR);
        self::assertIsObject($document);
        self::assertIsArray($document->verdicts);
        self::assertIsObject($document->verdicts[0]);
        $document->verdicts[0]->proof = 'the model said so';

        self::assertNotSame([], $this->schemaErrors(json_encode($document, JSON_THROW_ON_ERROR)));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function reviewWith(?ApprovalProof $first, ?ApprovalProof $second): ChangeReview
    {
        $vendor = new VerdictPerRole([
            'Look at part 1.' => $this->approval($first),
            'Look at part 2.' => $this->approval($second),
        ]);
        $delivered = 0;
        $work = function () use ($vendor, &$delivered): void {
            foreach (array_slice($this->fixture->bus->messages, $delivered) as $message) {
                $this->fixture->deliver($message, $vendor);
                ++$delivered;
            }

            foreach ($this->fixture->judgings() as $judging) {
                $this->fixture->judge($vendor)($judging);
            }
        };

        return $this->reviewChange($work, $vendor)->review($this->request());
    }

    private function approval(?ApprovalProof $proof): Verdict
    {
        $approval = new Verdict(Decision::Approve, [], [], []);

        return $proof instanceof ApprovalProof ? $approval->provedBy($proof) : $approval;
    }

    /**
     * @return array<string, string>
     */
    private function proofsInJson(ChangeReview $review): array
    {
        /** @var array{verdicts: list<array<string, mixed>>} $document */
        $document = json_decode($this->report()->asJson($review), true, flags: JSON_THROW_ON_ERROR);
        $proofs = [];

        foreach ($document['verdicts'] as $verdict) {
            if (array_key_exists('proof', $verdict)) {
                $proofs[(string) $verdict['tier']] = (string) $verdict['proof'];
            }
        }

        return $proofs;
    }

    /**
     * @return list<mixed>
     */
    private function schemaErrors(string $output): array
    {
        $validator = new Validator();
        $document = json_decode($output, flags: JSON_THROW_ON_ERROR);
        $validator->validate($document, json_decode((string) file_get_contents(self::SCHEMA)));

        return array_values($validator->getErrors());
    }

    private function reviewChange(Closure $work, Vendor $tiers): ReviewChange
    {
        $serializer = self::getContainer()->get('serializer.stored');
        $handler = $this->fixture->startHandlerOn($this->fixture->bus);

        return new ReviewChange(
            new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunReviewRound::class => [$handler]]))], unwrapExceptions: true),
            $this->fixture->transactions(),
            new StoredFindings($this->fixture->entities, $serializer, $this->fixture->machine('state_machine.review_round')),
            new RoundLedgerReading($this->fixture->ledger(), $this->fixture->ledgerPayloads(), new ConfiguredPrices([])),
            new ChangeDecision(),
            new StoredVerdicts($serializer),
            new WorkerOnSleep($this->fixture->clock, $work),
            new FailureInWords(),
            $tiers,
            $this->fixture->noFailedJudgings(),
            new UpperWait(),
        );
    }

    // Two tiers, so each reviewer's line and JSON row is told apart by its tier.
    private function request(): ChangeReviewRequest
    {
        $panel = new Panel(
            [
                new PanelReviewer(new ReviewerRole('role-1', 'Look at part 1.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1),
                new PanelReviewer(new ReviewerRole('role-2', 'Look at part 2.'), new ReviewerModel(Tier::Strong, Provider::Anthropic), 1),
            ],
            QuorumPolicy::All,
        );

        return new ChangeReviewRequest('alpha', __DIR__, RoundFixture::TASK, RoundFixture::DIFF, new RequestedRound(RoundFixture::CHANGE), SampleIdentity::of(RoundFixture::TASK, $panel), $panel);
    }

    private function report(): ReviewReport
    {
        return self::getContainer()->get(ReviewReport::class);
    }
}
