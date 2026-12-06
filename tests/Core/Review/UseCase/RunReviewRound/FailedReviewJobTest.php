<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\JobPrompt;
use Intakt\Core\Review\Infrastructure\ReviewerInJob;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Validator\Validation;

// From the job runner to the reviewer's state through the real reviewer in a job, because only the runner is scripted: the sandbox has no container engine.
#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(ReviewerInJob::class)]
#[CoversClass(ReviewJobFailure::class)]
#[CoversClass(ReviewJobFailed::class)]
final class FailedReviewJobTest extends KernelTestCase
{
    // Because CI runs as a user without a git identity, and git refuses a commit without one.
    private const array IDENTITY = ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false'];

    private string $folder = '';

    private string $worktree = '';

    private string $head = '';

    private ?JobSpec $ran = null;

    /** @var list<string> */
    private array $commitsInTheClone = [];

    public function testAJobWhoseCliFailsRecordsTheReviewerAsFailedInIntaktsWords(): void
    {
        $reviewer = $this->reviewedAfter("claude_code started\nclaude_code exited with 1\n");

        self::assertSame([ReviewerState::Failed, 'the reviewer\'s CLI claude_code exited with 1'], [$reviewer->state(), new FailureInWords()->of((string) $reviewer->failure())]);
    }

    public function testAJobThatRanOutOfTimeRecordsTheReviewerAsFailedInIntaktsWords(): void
    {
        $reviewer = $this->reviewedAfter("claude_code started\n", new JobEnd(JobCause::TimedOut, 137));

        self::assertSame([ReviewerState::Failed, 'the review job ran out of time'], [$reviewer->state(), new FailureInWords()->of((string) $reviewer->failure())]);
    }

    public function testTheFailedJobWasGivenACloneOfTheExactHeadAloneAtTheCheckoutPath(): void
    {
        $this->reviewedAfter("claude_code started\nclaude_code exited with 1\n");

        self::assertSame([$this->head], $this->commitsInTheClone);
        self::assertSame(ReviewJob::CHECKOUT, $this->ran?->inputs[0]->containerPath);
    }

    public function testTheFailedJobReachedOnlyItsVendor(): void
    {
        $this->reviewedAfter("claude_code started\nclaude_code exited with 1\n");

        self::assertSame(['api.anthropic.com'], [...$this->ran?->egress->hosts ?? []]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/intakt-failed-review-job-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/source');
        $this->git($this->folder.'/source', 'init', '--quiet', '--initial-branch=main');
        $this->commit("<?php\n");
        $this->head = $this->commit("<?php\n// changed\n");
        $this->worktree = $this->folder.'/worktree';
        $this->git($this->folder.'/source', 'worktree', 'add', '--quiet', '--detach', $this->worktree, $this->head);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
        parent::tearDown();
    }

    private function reviewedAfter(string $log, JobEnd $end = new JobEnd(JobCause::Exited, 0)): RoundReviewer
    {
        $fixture = new RoundFixture(
            self::getContainer(),
            checkoutRoot: $this->worktree,
            engine: new ContainerEngine('docker'),
            jobReviewer: $this->reviewerOn($this->failing($log, $end)),
        );
        $fixture->startAtHead(RoundFixture::CHANGE, $this->head);
        $fixture->deliver($fixture->bus->messages[0], new AnswerFromJob());

        return $fixture->reviewer($fixture->bus->messages[0]->reviewerId);
    }

    private function failing(string $log, JobEnd $end): JobRunner
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function (JobSpec $spec) use ($log, $end): JobResult {
            $this->ran = $spec;
            $this->commitsInTheClone = array_values(array_filter(explode("\n", $this->git($spec->inputs[0]->hostPath, 'rev-list', '--all')), static fn (string $line): bool => '' !== $line));

            return new JobResult($end, OutputFiles::of([
                ReviewJob::ANSWER => '{"type":"result","is_error":true,"result":"","usage":{"input_tokens":100,"output_tokens":20}}'."\n",
                ReviewJob::LOG => $log,
            ]));
        });

        return $runner;
    }

    private function reviewerOn(JobRunner $runner): ReviewerInJob
    {
        $logins = self::createStub(AccountLogins::class);
        $logins->method('claudeCode')->willReturn(new AccountLogin(new Account(Provider::ClaudeCode, 'team'), 'scripted-login'));

        return new ReviewerInJob(
            RemembersNothing::prompt(),
            new JobPrompt(new ResponseFormatFactory()),
            new HeadClones(new Filesystem(), $this->folder.'/clones'),
            new ReviewJob(new ReviewJobImages(['alpha' => 'intakt-job/alpha:review']), $runner, new Filesystem(), new MockClock('2026-11-25 10:00:00'), __DIR__.'/../../../../../docker/job/review.sh', $this->folder.'/prompts'),
            $logins,
            new VerdictParser(),
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
            StoredSerializerFactory::create(),
        );
    }

    private function git(string $directory, string ...$arguments): string
    {
        return new Process(['git', ...$arguments], $directory)->mustRun()->getOutput();
    }

    private function commit(string $content): string
    {
        file_put_contents($this->folder.'/source/Cart.php', $content);
        $this->git($this->folder.'/source', 'add', '--all');
        $this->git($this->folder.'/source', ...[...self::IDENTITY, 'commit', '--quiet', '--message', 'change']);

        return trim($this->git($this->folder.'/source', 'rev-parse', 'HEAD'));
    }
}
