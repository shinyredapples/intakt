<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\BuildTask;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\SplitUmbrellas;
use Intakt\Core\Build\Contract\UmbrellaTasks;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\BuildTaskRequest;
use Intakt\Core\Build\UseCase\BuildTask\EndedStep;
use Intakt\Core\Build\UseCase\BuildTask\OpenPullRequestOfTask;
use Intakt\Core\Build\UseCase\BuildTask\TaskAdmission;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\IssueReads;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Tests\Core\Build\ReadBackLedger;
use Intakt\Tests\Plugin\GitHubWorkSource\Issues;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TaskAdmission::class)]
#[UsesClass(OpenPullRequestOfTask::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(BuildTaskRequest::class)]
#[UsesClass(EndedStep::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenChangeListing::class)]
#[UsesClass(UmbrellaTasks::class)]
#[UsesClass(ReadBackLedger::class)]
final class TaskAdmissionTest extends TestCase
{
    private ReadBackLedger $ledger;

    public function testAnIssueWithAnOpenPullRequestOfThisInstallIsRefusedWithFixedWordsNamingIt(): void
    {
        $this->openedPullRequest();

        $task = $this->admission($this->listing('https://github.com/acme/alpha/pull/1'))->taskOf($this->request());

        self::assertSame('issue 7 of project "alpha" already has an open pull request of this install: https://github.com/acme/alpha/pull/1', $task);
    }

    public function testAnIssueWhosePullRequestIsNoLongerOpenIsAdmitted(): void
    {
        $this->openedPullRequest();

        $task = $this->admission($this->listing())->taskOf($this->request());

        self::assertInstanceOf(ListedIssue::class, $task);
        self::assertSame(7, $task->number);
    }

    public function testAnIssueWhosePullRequestsTheForgeCannotListIsRefusedWithTheReadsMessage(): void
    {
        $this->openedPullRequest();
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-02T10:00:00Z')));

        $task = $this->admission($forge)->taskOf($this->request());

        self::assertSame('The forge is rate limited until 2026-12-02T10:00:00+00:00.', $task);
    }

    public function testAnUmbrellaIsRefusedBeforeTheForgeIsAskedForItsPullRequests(): void
    {
        $this->openedPullRequest();
        $forge = $this->createMock(OpenChanges::class);
        $forge->expects(self::never())->method('listOpen');

        $task = $this->admission($forge, new UmbrellaTasks(7))->taskOf($this->request());

        self::assertSame('issue 7 of project "alpha" is split into parts, which are built in its place', $task);
    }

    public function testAReworkIsAdmittedWithTheTaskItWasGivenWithoutReadingTheIssueAgain(): void
    {
        $issues = self::createStub(IssueReads::class);
        $issues->method('readOpen')->willThrowException(new ForgeRateLimited(new DateTimeImmutable('2026-12-02T10:00:00Z')));
        $split = self::createStub(SplitUmbrellas::class);
        $split->method('of')->willReturn(new UmbrellaTasks());
        $given = Issues::task(7);

        $task = new TaskAdmission($issues, $split, new OpenPullRequestOfTask($this->ledger, $this->listing()))->reworkOf($this->request(), $given);

        self::assertSame($given, $task);
    }

    public function testAReworkOfAnUmbrellaIsRefused(): void
    {
        $task = $this->admission($this->listing(), new UmbrellaTasks(7))->reworkOf($this->request(), Issues::task(7));

        self::assertSame('issue 7 of project "alpha" is split into parts, which are built in its place', $task);
    }

    protected function setUp(): void
    {
        $this->ledger = new ReadBackLedger(new InMemoryLedger());
    }

    private function openedPullRequest(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::BuildStepEnded, new BuildRun('alpha', 7, 'run')->stepPayload(EndedStep::ofPullRequest(new ChangeId('https://github.com/acme/alpha/pull/1')))))->succeeded());
    }

    private function listing(string ...$changes): OpenChanges
    {
        $forge = self::createStub(OpenChanges::class);
        $forge->method('listOpen')->willReturn(OpenChangeListing::listed(array_map(static fn (string $change): OpenChange => new OpenChange(new ChangeId($change), new CommitId(str_repeat('a', 40)), new DateTimeImmutable('2026-12-01T10:00:00Z')), array_values($changes)), null));

        return $forge;
    }

    private function admission(OpenChanges $forge, UmbrellaTasks $umbrellas = new UmbrellaTasks()): TaskAdmission
    {
        $issues = self::createStub(IssueReads::class);
        $issues->method('readOpen')->willReturn(Issues::task(7));
        $split = self::createStub(SplitUmbrellas::class);
        $split->method('of')->willReturn($umbrellas);

        return new TaskAdmission($issues, $split, new OpenPullRequestOfTask($this->ledger, $forge));
    }

    private function request(): BuildTaskRequest
    {
        return new BuildTaskRequest('alpha', 7, 'remote', 'feat/task', 'clone', 'image');
    }
}
