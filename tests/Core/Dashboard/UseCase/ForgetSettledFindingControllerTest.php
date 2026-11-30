<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\FormIsRefused;
use Intakt\Core\Dashboard\Infrastructure\FormPress;
use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use Intakt\Core\Dashboard\UseCase\ForgetSettledFinding\ForgetSettledFindingController;
use Intakt\Core\Dashboard\UseCase\ShowMemory\ShowMemoryController;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\MemoryIndex;
use Intakt\Core\Memory\Contract\ProjectMemory;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Contract\SettledMemory;
use Intakt\Core\Memory\Contract\SettledQuery;
use Intakt\Core\Memory\Infrastructure\EmbeddingsNotConfigured;
use Intakt\Core\Memory\Infrastructure\MemoryDocuments;
use Intakt\Core\Memory\Infrastructure\StoreMemoryIndex;
use Intakt\Core\Memory\Infrastructure\StoreProjectMemory;
use Intakt\Core\Memory\Infrastructure\StoreSettledFindings;
use Intakt\Core\Review\Infrastructure\OptionalProjectMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LogLevel;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\VectorResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\Vector\Vector;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

// On the container's SQLite memory file, because the delete must reach the same store the reviewers' briefing reads.
#[Group('persistence')]
#[CoversClass(ForgetSettledFindingController::class)]
#[CoversClass(StoreSettledFindings::class)]
#[UsesClass(ShowMemoryController::class)]
#[UsesClass(FormPress::class)]
#[UsesClass(ProjectPaths::class)]
#[UsesClass(StoreMemoryIndex::class)]
#[UsesClass(StoreProjectMemory::class)]
#[UsesClass(OptionalProjectMemory::class)]
#[UsesClass(MemoryDocuments::class)]
#[UsesClass(SettledEntry::class)]
#[UsesClass(SettledFinding::class)]
#[UsesClass(SettledQuery::class)]
#[UsesClass(SettledMemory::class)]
#[UsesClass(CodeSnapshot::class)]
#[UsesClass(Paths::class)]
final class ForgetSettledFindingControllerTest extends DashboardPageTestCase
{
    private SettledFinding $finding;
    private bool $embeddingsDown;

    public function testADeletedSettledFindingIsNotGivenToReviewers(): void
    {
        $this->browser->request('POST', '/memory/forget', ['_token' => $this->token(), 'project' => 'alpha', 'entry' => $this->id()]);

        self::assertResponseRedirects('/memory?project=alpha', 303);
        self::assertSame([], $this->briefedOnTheFile());
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Deleted the settled finding on src/Thing.php');
        self::assertSelectorTextSame('.settled-empty', 'No settled finding is kept for this project.');
    }

    public function testTheOwnerDeletesAFindingOpenedBeforeTheEmbeddingProviderWentDown(): void
    {
        $token = $this->token();
        $this->embeddingsDown = true;

        $this->browser->request('POST', '/memory/forget', ['_token' => $token, 'project' => 'alpha', 'entry' => $this->id()]);

        self::assertResponseRedirects('/memory?project=alpha', 303);
        $this->embeddingsDown = false;
        self::assertSame([], $this->briefedOnTheFile());
    }

    public function testADeleteWithoutAValidFormTokenForgetsNothing(): void
    {
        $this->browser->request('POST', '/memory/forget', ['_token' => 'forged', 'project' => 'alpha', 'entry' => $this->id()]);

        self::assertResponseStatusCodeSame(400);
        self::assertLoggedError(LogLevel::WARNING, sprintf('Uncaught PHP Exception %s: "The form token is missing or wrong, so nothing was deleted."', FormIsRefused::class));
        self::assertEquals([$this->finding], $this->briefedOnTheFile());
    }

    public function testADeleteOfAnUnknownEntryAnswersNotFound(): void
    {
        $this->browser->request('POST', '/memory/forget', ['_token' => $this->token(), 'project' => 'alpha', 'entry' => 'no-such-entry']);

        self::assertResponseStatusCodeSame(404);
        self::assertLoggedError(LogLevel::WARNING, sprintf('Uncaught PHP Exception %s: "This project\'s memory holds no settled finding with this id."', NotFoundHttpException::class));
        self::assertEquals([$this->finding], $this->briefedOnTheFile());
    }

    public function testAnEntryPostedUnderAnotherProjectsNameIsNotDeleted(): void
    {
        $this->browser->request('POST', '/memory/forget', ['_token' => $this->token(), 'project' => 'beta', 'entry' => $this->id()]);

        self::assertResponseStatusCodeSame(404);
        self::assertLoggedError(LogLevel::WARNING, sprintf('Uncaught PHP Exception %s: "This project\'s memory holds no settled finding with this id."', NotFoundHttpException::class));
        self::assertEquals([$this->finding], $this->briefedOnTheFile());
    }

    // The container keeps the scripted embeddings across the page that hands out the token and the post that uses it.
    protected function setUp(): void
    {
        parent::setUp();
        $this->browser->disableReboot();
        $memoryFile = self::getContainer()->getParameter('kernel.cache_dir').'/memory.db';
        // Removed first, because the file outlives the kernel in the cache directory and rows of an earlier test would leak into this one.
        if (is_file($memoryFile)) {
            unlink($memoryFile);
        }

        // The test has no embedding account, so the scripted platform stands in for the one the install would call.
        $this->embeddingsDown = false;
        self::getContainer()->set(EmbeddingsNotConfigured::class, MockPlatformFactory::createPlatform(
            fn (Model $model, array|string|object $input): VectorResult => $this->embeddingsDown
                ? throw new TransportException('The embedding provider is down.')
                : new VectorResult(array_map(static fn (): Vector => new Vector([1.0, 0.0]), is_array($input) ? $input : [$input])),
        ));
        self::getContainer()->get('ai.store.sqlite.memory')->setup();
        $this->finding = new SettledFinding('alpha', 'run() catches every Throwable.', 'The worker boundary must survive any failure.', new CodeSnapshot('src/Thing.php', '', 'hash-1'));
        self::getContainer()->get(MemoryIndex::class)->settle($this->finding);
    }

    // Read from the memory view's form, because the token belongs to the browser's session.
    private function token(): string
    {
        return $this->browser->request('GET', '/memory?project=alpha')->filter('form.forget-settled input[name=_token]')->attr('value') ?? '';
    }

    private function id(): string
    {
        return new MemoryDocuments()->settledId($this->finding);
    }

    /**
     * @return list<SettledFinding>
     */
    private function briefedOnTheFile(): array
    {
        return self::getContainer()->get(ProjectMemory::class)->settledOn(new SettledQuery('alpha', new CodeSnapshot('src/Thing.php', '', 'hash-1')))->settled;
    }
}
