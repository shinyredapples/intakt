<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase;

use Intakt\Core\Dashboard\Infrastructure\FormPress;
use Intakt\Core\Dashboard\Infrastructure\ProjectPaths;
use Intakt\Core\Dashboard\UseCase\ForgetSettledFinding\ForgetSettledFindingController;
use Intakt\Core\Dashboard\UseCase\ShowMemory\ShowMemoryController;
use Intakt\Core\Memory\Contract\SettledFindings;
use Intakt\Core\Memory\Infrastructure\MemoryDocuments;
use Intakt\Core\Memory\Infrastructure\StoreSettledFindings;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LogLevel;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

// On the container's SQLite memory file without its table, because that is what a fresh install has until the store is set up.
#[Group('persistence')]
#[CoversClass(ShowMemoryController::class)]
#[CoversClass(ForgetSettledFindingController::class)]
#[CoversClass(StoreSettledFindings::class)]
#[UsesClass(FormPress::class)]
#[UsesClass(ProjectPaths::class)]
#[UsesClass(MemoryDocuments::class)]
final class MemoryViewBeforeSetupTest extends DashboardPageTestCase
{
    public function testTheMemoryPageShowsTheEmptyLineBeforeTheMemoryTableExists(): void
    {
        $this->browser->request('GET', '/memory?project=alpha');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.settled-empty', 'No settled finding is kept for this project.');
    }

    public function testADeleteAnswersNotFoundBeforeTheMemoryTableExists(): void
    {
        $this->browser->request('POST', '/memory/forget', ['_token' => $this->token(), 'project' => 'alpha', 'entry' => 'any-entry']);

        self::assertResponseStatusCodeSame(404);
        self::assertLoggedError(LogLevel::WARNING, sprintf('Uncaught PHP Exception %s: "This project\'s memory holds no settled finding with this id."', NotFoundHttpException::class));
    }

    public function testTheListIsEmptyBeforeTheMemoryTableExists(): void
    {
        self::assertSame([], self::getContainer()->get(SettledFindings::class)->of('alpha'));
    }

    public function testReadingTheListCreatesNoMemoryTable(): void
    {
        $this->browser->request('GET', '/memory?project=alpha');

        $tables = new PDO('sqlite:'.$this->memoryFile())->query('SELECT name FROM sqlite_master');
        self::assertNotFalse($tables);
        self::assertSame([], $tables->fetchAll());
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Removed first, because the file outlives the kernel in the cache directory and another test's table would hide the fresh install.
        if (is_file($this->memoryFile())) {
            unlink($this->memoryFile());
        }
    }

    private function memoryFile(): string
    {
        return self::getContainer()->getParameter('kernel.cache_dir').'/memory.db';
    }

    // Issued for a session of its own that the browser then holds, because the empty page has no form to read a token from.
    private function token(): string
    {
        $container = self::getContainer();
        $factory = $container->get('session.factory');
        self::assertInstanceOf(SessionFactoryInterface::class, $factory);
        $session = $factory->createSession();
        $request = new Request();
        $request->setSession($session);
        $container->get('request_stack')->push($request);
        $tokens = $container->get('security.csrf.token_manager');
        self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokens);
        $value = $tokens->getToken(ForgetSettledFindingController::TOKEN_ID)->getValue();
        $session->save();
        $this->browser->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));

        return $value;
    }
}
