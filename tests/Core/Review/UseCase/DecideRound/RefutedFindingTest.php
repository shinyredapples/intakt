<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\DecideRound;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DropKind;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Core\Review\Domain\CountedVote;
use Intakt\Core\Review\Domain\MissingFileOrTestClaim;
use Intakt\Core\Review\Domain\MissingNameClaim;
use Intakt\Core\Review\Infrastructure\CheckedOutFile;
use Intakt\Core\Review\Infrastructure\DeclaredNames;
use Intakt\Core\Review\Infrastructure\DeclaredTests;
use Intakt\Core\Review\Infrastructure\SoughtName;
use Intakt\Core\Review\UseCase\DecideRound\DecidedRounds;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Core\Review\UseCase\DecideRound\DecideRoundHandler;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Tests\Core\Git\TemporaryRepository;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

// On a real checkout of the head, because only a declaration the lookup reads there may refute a finding.
#[Group('persistence')]
#[CoversClass(DecideRoundHandler::class)]
#[CoversClass(DecidedRounds::class)]
#[CoversClass(CountedVote::class)]
#[UsesClass(DroppedFinding::class)]
#[UsesClass(DecidedFindings::class)]
#[UsesClass(MissingFileOrTestClaim::class)]
#[UsesClass(MissingNameClaim::class)]
#[UsesClass(SoughtName::class)]
#[UsesClass(DeclaredNames::class)]
#[UsesClass(DeclaredTests::class)]
#[UsesClass(CheckedOutFile::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(Finding::class)]
#[UsesClass(SearchTarget::class)]
#[UsesClass(Verdict::class)]
final class RefutedFindingTest extends KernelTestCase
{
    private const string THING = "<?php\n\nnamespace Shop;\n\nfinal class Thing\n{\n    public function guard(): void\n    {\n    }\n}\n";
    private const string HELPER = "<?php\n\nnamespace Shop;\n\nfinal class Helper\n{\n}\n";

    private RoundFixture $fixture;

    private TemporaryRepository $checkout;

    public function testAFindingClaimingAClassTheHeadDeclaresIsMissingIsRecordedAsRefuted(): void
    {
        $this->checkOut(['src/Helper.php' => self::HELPER]);

        $this->decide($this->roundReporting($this->claiming('The class `Helper` does not exist.', 'Helper')));

        self::assertSame([['F1', DropKind::DeclaredName->value, 'the head declares the class `Helper` that the finding says is missing']], $this->dropped());
    }

    public function testAReviewerWhoseOnlyFindingTheHeadRefutedVotesApprove(): void
    {
        $this->checkOut(['src/Helper.php' => self::HELPER]);

        $this->decide($this->roundReporting($this->claiming('The class `Helper` does not exist.', 'Helper')));

        self::assertSame([Decision::Approve->value, Decision::Approve->value], $this->votes());
    }

    public function testAClaimTheLookupIsUncertainAboutStaysForTheVerdictStep(): void
    {
        $this->checkOut(['src/Helper.php' => self::HELPER, 'lib/Helper.php' => self::HELPER]);

        self::assertSame([['F1', 'The class `Helper` does not exist.']], $this->askedAbout($this->roundReporting($this->claiming('The class `Helper` does not exist.', 'Helper'))));
    }

    public function testAClaimQuotingAnErrorStaysForTheVerdictStep(): void
    {
        $this->checkOut(['src/Helper.php' => self::HELPER]);
        $text = 'The class `Helper` does not exist: "Class Shop\Helper not found".';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'Helper'))));
    }

    public function testAClaimThatAlsoSaysTheNameExistsStaysForTheVerdictStep(): void
    {
        $this->checkOut(['src/Helper.php' => self::HELPER]);
        $text = 'The class `Helper` does not exist. `Helper` is declared in the old module.';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'Helper'))));
    }

    public function testAMissingCallStaysForTheVerdictStepThoughTheHeadDeclaresTheMethod(): void
    {
        $this->checkOut([]);
        $text = 'Authorization bypass: `Thing::guard()` is missing, so any user may save';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'Thing::guard()'))));
    }

    public function testAClaimAboutANameTheHeadDoesNotDeclareSkipsTheQuoteCheckAndReachesTheVerdictStep(): void
    {
        $this->checkOut([]);

        self::assertSame([['F1', 'The class `Ghost` does not exist.']], $this->askedAbout($this->roundReporting($this->claiming('The class `Ghost` does not exist.', 'Ghost'))));
        self::assertSame([], $this->dropped());
    }

    public function testAFindingClaimingAFileOutsideTheDiffIsMissingIsRecordedAsRefutedWhenTheHeadHoldsIt(): void
    {
        $this->checkOut(['config/services.yaml' => "services: ~\n"]);

        $this->decide($this->roundReporting($this->claiming('The file `config/services.yaml` does not exist.', 'config/services.yaml', SearchTargetKind::File)));

        self::assertSame([['F1', DropKind::DeclaredName->value, 'the head contains the file `config/services.yaml` that the finding says is missing']], $this->dropped());
        self::assertSame([Decision::Approve->value, Decision::Approve->value], $this->votes());
    }

    public function testAFindingClaimingAGenuinelyMissingFileReachesTheVerdictStepWithoutAQuoteCheck(): void
    {
        $this->checkOut([]);
        $text = 'The file `config/services.yaml` does not exist.';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'config/services.yaml', SearchTargetKind::File))));
        self::assertSame([], $this->dropped());
    }

    public function testAFileClaimNamingADirectoryOrAnUnsafePathStaysForTheVerdictStep(): void
    {
        $this->checkOut([]);
        $text = 'The file `src` does not exist.';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'src', SearchTargetKind::File))));
        self::assertSame([], $this->dropped());
    }

    public function testAFindingClaimingATestTheHeadDeclaresIsMissingIsRecordedAsRefuted(): void
    {
        $this->checkOut(['tests/ThingTest.php' => "<?php\n\nnamespace Shop\\Tests;\n\nfinal class ThingTest extends \\PHPUnit\\Framework\\TestCase\n{\n    public function testGuards(): void\n    {\n    }\n}\n"]);

        $this->decide($this->roundReporting($this->claiming('The test `ThingTest::testGuards` is missing.', 'ThingTest::testGuards', SearchTargetKind::Test)));

        self::assertSame([['F1', DropKind::DeclaredName->value, 'the head declares the test `ThingTest::testGuards` that the finding says is missing']], $this->dropped());
    }

    public function testAFindingClaimingAGenuinelyMissingTestReachesTheVerdictStep(): void
    {
        $this->checkOut([]);
        $text = 'The test `ThingTest::testGuards` is missing.';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'ThingTest::testGuards', SearchTargetKind::Test))));
        self::assertSame([], $this->dropped());
    }

    public function testAFileClaimWithAnotherAllegationStaysForTheVerdictStepThoughTheFileExists(): void
    {
        $this->checkOut(['config/services.yaml' => "services: ~\n"]);
        $text = 'The file `config/services.yaml` does not exist, so the handler is never wired.';

        self::assertSame([['F1', $text]], $this->askedAbout($this->roundReporting($this->claiming($text, 'config/services.yaml', SearchTargetKind::File))));
    }

    protected function setUp(): void
    {
        $this->checkout = new TemporaryRepository();
    }

    protected function tearDown(): void
    {
        $this->checkout->remove();
        parent::tearDown();
    }

    /**
     * @param array<string, string> $files
     */
    private function checkOut(array $files): void
    {
        $this->checkout->commitFile('src/Thing.php', self::THING);
        foreach ($files as $path => $content) {
            $this->checkout->commitFile($path, $content);
        }

        $this->fixture = new RoundFixture(self::getContainer(), new ConfiguredProjectModes([]), $this->checkout->path);
    }

    private function claiming(string $text, string $target, SearchTargetKind $kind = SearchTargetKind::Name): Finding
    {
        return new Finding('A', Severity::P1, 'src/Thing.php', 5, null, $text, FixableBy::Builder, false, null, null, search_target: new SearchTarget($kind, $target));
    }

    // With a second reviewer who approves, because reviewers who disagree send every kept finding to the model.
    private function roundReporting(Finding $finding): string
    {
        $round = $this->fixture->startWithDiffAtHead(RoundFixture::CHANGE, SampleIdentity::HEAD, RoundFixture::DIFF);
        $vendor = new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [$finding], [], []), 'Look at part 2.' => new Verdict(Decision::Approve, [], [], [])]);

        foreach ($this->fixture->bus->messages as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $round;
    }

    private function decide(string $round): void
    {
        $this->fixture->judge(new ScriptedDecision(new VerdictStepCall([])))(new DecideRound($round));
    }

    /**
     * @return list<array{string, string}>
     */
    private function askedAbout(string $round): array
    {
        $judge = new ScriptedDecision(new VerdictStepCall([]));
        $this->fixture->judge($judge)(new DecideRound($round));
        self::assertInstanceOf(VerdictStepRequest::class, $judge->asked);

        return array_map(static fn (Finding $finding): array => [$finding->id, $finding->text], $judge->asked->findings);
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function dropped(): array
    {
        $dropped = $this->judgeDone()['dropped'];
        self::assertIsList($dropped);
        $rows = [];

        foreach ($dropped as $entry) {
            self::assertIsArray($entry);
            $rows[] = [$entry['id'], $entry['kind'], $entry['reason']];
        }

        return $rows;
    }

    /**
     * @return list<mixed>
     */
    private function votes(): array
    {
        $votes = $this->judgeDone()['votes'];
        self::assertIsArray($votes);

        return array_values($votes);
    }

    /**
     * @return array<string, mixed>
     */
    private function judgeDone(): array
    {
        $events = array_values(array_filter(iterator_to_array($this->fixture->ledger()->readInOrder()), static fn (RecordedEvent $event): bool => LedgerEventKind::JudgeDone === $event->event->kind));
        self::assertCount(1, $events);
        /** @var array<string, mixed> $payload */
        $payload = json_decode($events[0]->event->payload, true, 8, JSON_THROW_ON_ERROR);

        return $payload;
    }
}
