<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use Intakt\Core\Dashboard\UseCase\ShowMemory\ShowMemoryController;
use Intakt\Core\Memory\Contract\CodeSnapshot;
use Intakt\Core\Memory\Contract\ProjectMemoryNeedsEmbeddingModel;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFinding;
use Intakt\Core\Memory\Contract\SettledFindings;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

#[CoversClass(ShowMemoryController::class)]
#[UsesClass(ProjectPaths::class)]
#[UsesClass(SettledEntry::class)]
#[UsesClass(SettledFinding::class)]
#[UsesClass(CodeSnapshot::class)]
final class ShowMemoryControllerTest extends DashboardPageTestCase
{
    public function testTheMemoryViewListsTheProjectsSettledFindingsWithTheirReasons(): void
    {
        $this->settled(new SettledEntry('id-1', new SettledFinding('alpha', 'run() catches every Throwable.', 'The worker boundary must survive any failure.', new CodeSnapshot('src/Thing.php', '', 'hash-1'))));

        $crawler = $this->browser->request('GET', '/memory?project=alpha');

        self::assertResponseIsSuccessful();
        self::assertSame('src/Thing.php: run() catches every Throwable.', $crawler->filter('.settled-entry p')->first()->text());
        self::assertSame('Reason: The worker boundary must survive any failure.', $crawler->filter('.settled-entry p.small')->text());
        self::assertSame('id-1', $crawler->filter('form.forget-settled input[name=entry]')->attr('value'));
        self::assertSame('alpha', $crawler->filter('form.forget-settled input[name=project]')->attr('value'));
    }

    public function testTheDeleteButtonIsADangerButtonThatAsksToBeClickedAgain(): void
    {
        $this->settled(new SettledEntry('id-1', new SettledFinding('alpha', 'Text.', 'Reason.', new CodeSnapshot('a.php', '', 'h'))));

        $button = $this->browser->request('GET', '/memory?project=alpha')->filter('form.forget-settled button[type=submit]');

        self::assertSame('btn danger', $button->attr('class'));
        self::assertSame('Click again to delete', $button->attr('data-arm-confirm'));
    }

    public function testAFindingTextIsEscaped(): void
    {
        $this->settled(new SettledEntry('id-1', new SettledFinding('alpha', '<script>alert(1)</script>', 'Reason.', new CodeSnapshot('a.php', '', 'h'))));

        $this->browser->request('GET', '/memory?project=alpha');

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', (string) $this->browser->getResponse()->getContent());
    }

    public function testAProjectWithoutSettledFindingsShowsTheEmptyLine(): void
    {
        $this->settled();

        $this->browser->request('GET', '/memory?project=alpha');

        self::assertSelectorTextSame('.settled-empty', 'No settled finding is kept for this project.');
    }

    public function testAnInstallWithoutAnEmbeddingModelSaysWhyTheListIsEmpty(): void
    {
        $missing = $this->createStub(SettledFindings::class);
        $missing->method('of')->willThrowException(new ProjectMemoryNeedsEmbeddingModel());
        self::getContainer()->set(SettledFindings::class, $missing);

        $this->browser->request('GET', '/memory?project=alpha');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.settled-unavailable', 'Project memory needs an embedding model');
    }

    public function testTheViewWithoutAProjectAnswersNotFound(): void
    {
        $this->settled();

        $this->browser->request('GET', '/memory');

        self::assertResponseStatusCodeSame(404);
        self::assertLoggedError(LogLevel::WARNING, sprintf('Uncaught PHP Exception %s: "Name a project to see its memory."', NotFoundHttpException::class));
    }

    private function settled(SettledEntry ...$entries): void
    {
        $settled = $this->createStub(SettledFindings::class);
        $settled->method('of')->willReturn(array_values($entries));
        self::getContainer()->set(SettledFindings::class, $settled);
    }
}
