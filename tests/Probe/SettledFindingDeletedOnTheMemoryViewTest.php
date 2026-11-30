<?php

declare(strict_types=1);

namespace Intakt\Tests\Probe;

use Intakt\Core\Dashboard\UseCase\ForgetSettledFinding\ForgetSettledFindingController;
use Intakt\Core\Dashboard\UseCase\ShowMemory\ShowMemoryController;
use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Contract\SettledMemory;
use Intakt\Core\Memory\Contract\SettledQuery;
use Intakt\Core\Memory\Infrastructure\EmbeddingsNotConfigured;
use Intakt\Core\Memory\Infrastructure\MemoryDocuments;
use Intakt\Core\Memory\Infrastructure\StoreMemoryIndex;
use Intakt\Core\Memory\Infrastructure\StoreProjectMemory;
use Intakt\Core\Memory\Infrastructure\StoreSettledFindings;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\JudgedFinding;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Infrastructure\OptionalProjectMemory;
use Intakt\Core\Review\Infrastructure\ReviewerMemory;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Core\Review\Infrastructure\SettledCode;
use Intakt\Core\Review\UseCase\JudgeRound\JudgeRound;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\RejectedFindings;
use Intakt\Core\Review\UseCase\SettleRejectedFindings\SettleRejectedFindingHandler;
use Intakt\Tests\Core\Review\UseCase\JudgeRound\ScriptedJudgement;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Intakt\Tests\Support\WebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\UuidV7;

// Run through bin/probe, because only a booted instance gives the dashboard's routes, session and the configured SQLite memory file together: a round whose P3 the scripted judge rejects, the memory view listing it, the owner's delete through the view's form, and the next round's reviewer prompt without it.
#[Group('persistence')]
#[CoversClass(ShowMemoryController::class)]
#[CoversClass(ForgetSettledFindingController::class)]
#[CoversClass(StoreSettledFindings::class)]
#[UsesClass(RejectedFindings::class)]
#[UsesClass(SettleRejectedFindingHandler::class)]
#[UsesClass(ReviewerMemory::class)]
#[UsesClass(SettledCode::class)]
#[UsesClass(ReviewerPrompt::class)]
#[UsesClass(OptionalProjectMemory::class)]
#[UsesClass(StoreMemoryIndex::class)]
#[UsesClass(StoreProjectMemory::class)]
#[UsesClass(MemoryDocuments::class)]
#[UsesClass(SettledEntry::class)]
#[UsesClass(SettledFinding::class)]
#[UsesClass(SettledQuery::class)]
#[UsesClass(SettledMemory::class)]
#[UsesClass(CodeSnapshot::class)]
final class SettledFindingDeletedOnTheMemoryViewTest extends WebTestCase
{
    private const string FILE = 'src/Thing.php';

    private KernelBrowser $browser;

    private string $checkout;

    public function testTheOwnerDeletesASettledFindingOnTheMemoryViewAndTheNextBriefingLacksIt(): void
    {
        $fixture = new RoundFixture(self::getContainer(), checkoutRoot: $this->checkout);
        $this->settleARejectedFinding($fixture);
        $before = $this->nextBriefing($fixture);

        $view = $this->browser->request('GET', '/memory?project=alpha');
        $listed = $view->filter('.settled-entry')->each(static fn ($entry): string => $entry->text(normalizeWhitespace: true));
        $form = $view->filter('form.forget-settled');
        $this->browser->request('POST', (string) $form->attr('action'), [
            '_token' => $form->filter('input[name=_token]')->attr('value'),
            'project' => $form->filter('input[name=project]')->attr('value'),
            'entry' => $form->filter('input[name=entry]')->attr('value'),
        ]);
        $answer = $this->browser->getResponse();
        $after = $this->browser->followRedirect();
        $briefing = $this->nextBriefing($fixture);

        fwrite(STDOUT, PHP_EOL.'reviewer briefing before the delete:'.PHP_EOL.$before.PHP_EOL
            .'GET /memory?project=alpha, listed: '.json_encode($listed).PHP_EOL
            .'POST /memory/forget: '.$answer->getStatusCode().' to '.$answer->headers->get('Location').PHP_EOL
            .'flash: '.$after->filter('.flash-success')->text().PHP_EOL
            .'GET /memory?project=alpha after: '.$after->filter('#settled-h + p, .settled')->text().PHP_EOL
            .'next round reviewer briefing after the delete (memory messages):'.PHP_EOL.('' === $briefing ? '(no project memory message)' : $briefing).PHP_EOL);
        self::assertStringContainsString("src/Thing.php: run() catches every Throwable.\nReason: The worker boundary must survive any failure.", $before);
        self::assertSame(['src/Thing.php: run() catches every Throwable. Reason: The worker boundary must survive any failure. Delete'], $listed);
        self::assertSame(303, $answer->getStatusCode());
        self::assertSame('No settled finding is kept for this project.', $after->filter('.settled-empty')->text());
        self::assertStringNotContainsString('already settled', $briefing);
    }

    protected function setUp(): void
    {
        $port = $_SERVER['DASHBOARD_PORT'] ?? null;
        // The instance's own port, because the dashboard refuses a request for any other host.
        $this->browser = self::createClient(server: ['HTTP_HOST' => 'localhost:'.(is_string($port) ? $port : '7780')]);
        // Keeps the scripted embeddings across the page that hands out the token and the post that uses it.
        $this->browser->disableReboot();
        $memoryFile = self::getContainer()->getParameter('kernel.cache_dir').'/memory.db';
        // Removed first, because the file outlives the kernel in the cache directory and rows of an earlier test would leak into this one.
        if (is_file($memoryFile)) {
            unlink($memoryFile);
        }

        // The probe runs offline and the instance has no embedding account, so the scripted platform stands in for the one the install would call.
        self::getContainer()->set(EmbeddingsNotConfigured::class, MockPlatformFactory::createPlatform(
            static fn (Model $model, array|string|object $input): VectorResult => new VectorResult(array_map(static fn (): Vector => new Vector([1.0, 0.0]), is_array($input) ? $input : [$input])),
        ));
        self::getContainer()->get('ai.store.sqlite.memory')->setup();
        // A plain directory, because the probe's sandbox runs no git and the reviewers read only the files.
        $this->checkout = sys_get_temp_dir().'/settled-memory-view-'.bin2hex(random_bytes(6));
        new Filesystem()->dumpFile($this->checkout.'/'.self::FILE, "<?php\n// run() catches every Throwable on purpose\n");
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->checkout);
        parent::tearDown();
    }

    private function settleARejectedFinding(RoundFixture $fixture): void
    {
        $round = $fixture->start(1);
        $fixture->deliver($fixture->bus->messages[0], new VerdictPerRole(['Look at part 1.' => new Verdict(Decision::Changes, [new Finding('A', Severity::P3, self::FILE, 2, null, 'run() catches every Throwable.', FixableBy::Builder, false, null, null)], [], [])]));
        $fixture->judge(new ScriptedJudgement(new Judgement([new JudgedFinding('F1', Mark::Reject, null, 'The worker boundary must survive any failure.')])))(new JudgeRound($round->id()->toRfc4122()));

        foreach ($fixture->settlements->messages as $settle) {
            self::getContainer()->get(SettleRejectedFindingHandler::class)($settle);
        }
    }

    // From the container's ReviewerPrompt on a new round, because what a reviewer is handed, not the store, must show the delete.
    private function nextBriefing(RoundFixture $fixture): string
    {
        $round = $fixture->start(1);
        $brief = new ReviewBrief(new ChangeUnderReview($round->project(), 'Task.', $round->diff()), [], 2);
        $messages = self::getContainer()->get(ReviewerPrompt::class)->messagesFor(new ReviewerConversation('You review.', new UuidV7()), $brief, new Checkout($round->checkoutRoot()))->getMessages();
        $memory = array_filter($messages, static fn (object $message): bool => $message instanceof UserMessage && str_contains((string) $message->asText(), 'project memory'));

        return implode(PHP_EOL, array_map(static fn (UserMessage $message): string => (string) $message->asText(), $memory));
    }
}
