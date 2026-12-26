<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Closure;
use FilesystemIterator;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\CodexAccountErrors;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\ChangeUnderReview;
use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\JobVerdict;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Contract\VerdictParser;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\JobPrompt;
use Intakt\Core\Review\Infrastructure\ProbeFolder;
use Intakt\Core\Review\Infrastructure\ProbeRequests;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitedLine;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\CitingVerdict;
use Intakt\Core\Review\Infrastructure\ReviewerInJob;
use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobAnswer;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Support\StoredSerializerFactory;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\AI\Platform\StructuredOutput\ResponseFormatFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Validator\Validation;

// A probe's way from a reviewer in a job to its finding, with a stand-in sandbox, because there is no container engine here.
#[CoversClass(ReviewerInJob::class)]
#[CoversClass(ProbeRequests::class)]
#[CoversClass(ReviewProbes::class)]
#[UsesClass(ReviewJob::class)]
#[UsesClass(ProbeFolder::class)]
#[UsesClass(ReviewJobAnswer::class)]
#[UsesClass(ReviewJobImages::class)]
#[UsesClass(ReviewJobRequest::class)]
#[UsesClass(ReviewerPrompt::class)]
#[UsesClass(HeadClones::class)]
#[UsesClass(JobPrompt::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(Checkout::class)]
#[UsesClass(JobReview::class)]
#[UsesClass(JobVerdict::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeRan::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(ProbeTarget::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(RunProbe::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(Evidence::class)]
#[UsesClass(Finding::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(VerdictParser::class)]
#[UsesClass(CitingVerdict::class)]
#[UsesClass(CitedLine::class)]
final class ProbeInReviewJobTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../../docker/job/review.sh';

    private const string SCRIPTED_CODEX = __DIR__.'/../fixtures/scripted-codex.mjs';

    private const array IDENTITY = ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false'];

    private const string PROBE = "<?php\nrequire __DIR__.'/../../src/Cart.php';\necho 'total: ', cart_total([1, 2]), \"\\n\";\n";

    private const string DIFF = "diff --git a/src/Cart.php b/src/Cart.php\n--- a/src/Cart.php\n+++ b/src/Cart.php\n@@ -1 +1,2 @@\n <?php\n+// changed\n";

    private const string CODEX_LOGIN = '{"OPENAI_API_KEY":null,"tokens":{"id_token":"PLANT-codex-id","access_token":"PLANT-codex-access","refresh_token":"PLANT-codex-refresh","account_id":"acc-1"},"last_refresh":"2026-12-01T00:00:00Z"}';

    private string $folder = '';

    private string $head = '';

    private string $worktree = '';

    private string $clone = '';

    /** @var list<RunProbe> */
    private array $ran = [];

    private string $printed = "total: 4\n";

    public function testAFindingAReviewerInAJobProvedWithAProbeCarriesThatProbeAndTheOutputIntaktRecorded(): void
    {
        $this->givenACodexThatRunsAProbeAndCitesIt('total: 2');

        $verdict = $this->reviewInAJob()->verdict();

        self::assertSame([ProbeCanary::NAME, 'CartProbe.php'], array_map(static fn (RunProbe $run): string => $run->probe->name, $this->ran));
        self::assertSame([$this->head, $this->head], array_map(static fn (RunProbe $run): string => $run->at->commit->hash, $this->ran));
        self::assertStringContainsString('The probe ran and exited with 0. This run is run-1.', $this->toolAnswer());
        self::assertEquals(new Evidence(self::PROBE, "total: 4\n"), $verdict->findings[0]->evidence);
    }

    public function testAProbeOverASpentBudgetGivesTheReviewerARefusalAndItsFindingNoEvidence(): void
    {
        $this->givenACodexThatRunsAProbeAndCitesIt('total: 2');
        $probes = new JobProbes($this->target());
        for ($run = 0; $run < 10; ++$run) {
            // Broken runs, so the run-1 the finding cites shows nothing and only the refusal decides its evidence.
            $probes->keepRun(new ProbeRan(new ProbeFile('Earlier.php', self::PROBE), ProbeOutcome::pathBroken('install failed')));
        }

        $verdict = $this->reviewInAJob($probes)->verdict();

        self::assertSame([], $this->ran);
        self::assertStringStartsWith('The review\'s probe budget is spent (0 runs', $this->toolAnswer());
        self::assertNull($verdict->findings[0]->evidence);
    }

    // An opaque token of the job's own login, which the general redaction does not know; kept without it, because a retry job may log in anew.
    public function testAProbeOutputHoldingTheJobsLoginIsKeptAndAnsweredWithoutIt(): void
    {
        $this->givenACodexThatRunsAProbeAndCitesIt('total: 2');
        $this->printed = "token: PLANT-codex-access\n";
        $probes = new JobProbes($this->target());

        $this->reviewInAJob($probes);
        $kept = $probes->shownBy('run-1')?->asEvidence(static fn (string $text): string => $text)->output;

        self::assertStringContainsString('token: ', (string) $kept);
        self::assertStringNotContainsString('PLANT-codex-access', $kept.$this->toolAnswer());
    }

    // The sandbox runs the reviewer's own code, so what it is asked to run is all that could hand that code the login.
    public function testTheSandboxIsAskedToRunTheProbeWithNothingOfTheJobsLogin(): void
    {
        $this->givenACodexThatRunsAProbeAndCitesIt('total: 2');

        $this->reviewInAJob();

        self::assertCount(2, $this->ran);
        self::assertStringContainsString('cart_total([1, 2])', print_r($this->ran, true));
        self::assertStringNotContainsString('PLANT-codex', print_r($this->ran, true));
    }

    #[Override]
    protected function setUp(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('This user ignores file permissions (superuser), so no checkout is read-only.');
        }
        if (null === new ExecutableFinder()->find('node')) {
            self::markTestSkipped('The probe tool runs on node, which this machine lacks.');
        }
        $this->folder = sys_get_temp_dir().'/intakt-probe-in-review-job-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir([$this->folder.'/source', $this->folder.'/bin', $this->folder.'/output', $this->folder.'/job']);
        $this->git($this->folder.'/source', 'init', '--quiet', '--initial-branch=main');
        $this->commit("<?php\n");
        $this->head = $this->commit("<?php\n// changed\n");
        $this->worktree = $this->folder.'/worktree';
        $this->git($this->folder.'/source', 'worktree', 'add', '--quiet', '--detach', $this->worktree, $this->head);
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->changeModes($this->clone, static fn (int $mode): int => $mode | 0o200);
        new Filesystem()->remove($this->folder);
    }

    // Scripted, because no test reaches a vendor; the evidence claims an output Intakt never recorded.
    private function givenACodexThatRunsAProbeAndCitesIt(string $claimed): void
    {
        $calls = json_encode([['run_probe', ['name' => 'CartProbe.php', 'content' => self::PROBE]]], JSON_THROW_ON_ERROR);
        $node = (string) new ExecutableFinder()->find('node');
        file_put_contents($this->folder.'/bin/codex', "#!/bin/sh\nexec ".escapeshellarg($node).' '.escapeshellarg(self::SCRIPTED_CODEX).' "$RECORD" '.escapeshellarg($calls)." \"\$@\"\n");
        chmod($this->folder.'/bin/codex', 0o755);
        $finding = ['id' => 'F1', 'severity' => 'P1', 'file' => 'src/Cart.php', 'line' => 2, 'symbol' => null, 'text' => 'The total is off by one.', 'fixable_by' => 'developer', 'repeat' => false, 'requirement' => null, 'evidence' => ['probe' => 'run-1', 'output' => $claimed], 'regression' => false, 'title' => 'The cart total is wrong', 'kind' => 'logic'];
        file_put_contents($this->folder.'/agent-message.txt', json_encode(['verdict' => 'changes', 'findings' => [$finding], 'resolved' => [], 'follow_ups' => [], 'cited' => [['file' => 'src/Cart.php', 'line' => 2, 'side' => 'added']]], JSON_THROW_ON_ERROR));
    }

    private function reviewInAJob(?JobProbes $probes = null): JobVerdict
    {
        $request = new ReviewRequest(new Checkout($this->worktree), new ReviewBrief(new ChangeUnderReview('alpha', 'Add a cart.', self::DIFF), [], 1), new ReviewerConversation('You review for correctness.', new UuidV7(), lane: ReviewLane::Code));
        $job = new JobReview(new CommitId($this->head), 'correctness', self::createStub(JobReviewer::class), JobReview::LONGEST_SECONDS, $probes ?? new JobProbes($this->target()));

        return $this->reviewer()->review($request, $job, new ResolvedModel(Provider::Codex, 'gpt-5.5'));
    }

    private function target(): ProbeTarget
    {
        return new ProbeTarget(new BootAt('alpha', new ChangeSource($this->folder.'/source', 'main'), new CommitId($this->head), ''), new CommitId(str_repeat('b', 40)));
    }

    private function reviewer(): ReviewerInJob
    {
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback($this->ranWithLooks(...));
        $logins = self::createStub(AccountLogins::class);
        $logins->method('codex')->willReturn(new AccountLogin(new Account(Provider::Codex, 'team'), self::CODEX_LOGIN));
        $sandbox = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [$this->sandboxed(...)]]))]);
        $job = new ReviewJob(new ReviewJobImages(['alpha' => 'intakt-job/alpha:review']), $runner, new Filesystem(), new MockClock(), self::createStub(CodexAccountErrors::class), self::createStub(AccountCooldowns::class), self::SCRIPT, $this->folder.'/prompts', new ReviewProbes($sandbox));

        return new ReviewerInJob(RemembersNothing::prompt(), new JobPrompt(new ResponseFormatFactory()), new HeadClones(new Filesystem(), $this->folder.'/clones'), $job, $logins, new VerdictParser(), Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(), StoredSerializerFactory::create());
    }

    // Every 50 ms, because a request is only seen at a look; read-only, because the job's mount makes the clone so.
    private function ranWithLooks(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        $this->clone = $spec->inputs[0]->hostPath;
        $this->changeModes($this->clone, static fn (int $mode): int => $mode & ~0o222);
        $run = $this->scriptOf($spec);
        $run->start();
        while ($run->isRunning()) {
            $watcher?->shouldWindDown($this->outputSoFar());
            usleep(50_000);
        }

        return new JobResult(new JobEnd(JobCause::Exited, $run->getExitCode() ?? 1), $this->outputSoFar());
    }

    private function scriptOf(JobSpec $spec): Process
    {
        $hostPaths = array_column(array_map(static fn (JobInput $input): array => [$input->containerPath, $input->hostPath], $spec->inputs), 1, 0);
        $arguments = array_map(static fn (string $argument): string => $hostPaths[$argument] ?? $argument, array_slice([...$spec->command], 4));
        $arguments[2] = $this->folder.'/prompt.md';
        new Filesystem()->copy($hostPaths[ReviewJob::PROMPT], $arguments[2]);
        $proxy = 'http://egress-proxy:3128';
        $environment = ['HOME' => $this->folder.'/job', 'TMPDIR' => $this->folder.'/job', 'INTAKT_JOB_OUTPUT' => $this->folder.'/output', 'INTAKT_JOB_EGRESS' => 'chatgpt.com', 'INTAKT_REDUCED_MODE' => false, 'HTTP_PROXY' => $proxy, 'HTTPS_PROXY' => $proxy, 'http_proxy' => $proxy, 'https_proxy' => $proxy, 'NO_PROXY' => false, 'no_proxy' => false, 'XDG_CONFIG_HOME' => false, 'PATH' => $this->folder.'/bin:'.getenv('PATH'), 'RECORD' => $this->folder];

        return new Process(['/bin/sh', '-c', (string) file_get_contents(self::SCRIPT), 'intakt-review', ...$arguments], null, $environment, timeout: 30);
    }

    private function outputSoFar(): JobOutput
    {
        $files = [];
        foreach (new Finder()->files()->in($this->folder.'/output')->depth('== 0') as $file) {
            $files[] = new JobOutputFile($file->getFilename(), $file->getContents());
        }

        return new JobOutput(...$files);
    }

    // The no-network sandbox's stand-in: the canary passes, and the reviewer's probe prints what the head's code would.
    private function sandboxed(RunProbe $run): ProbeOutcome
    {
        $this->ran[] = $run;

        return ProbeCanary::NAME === $run->probe->name ? ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\n", 1.0) : ProbeOutcome::ran(0, $this->printed, 1.0);
    }

    private function toolAnswer(): string
    {
        /** @var array{sessions: array{intakt_probe: array{calls: list<array{result: array{content: list<array{text: string}>}}>}}} $recorded */
        $recorded = json_decode(new Filesystem()->readFile($this->folder.'/mcp.json'), true, flags: JSON_THROW_ON_ERROR);

        return $recorded['sessions']['intakt_probe']['calls'][0]['result']['content'][0]['text'];
    }

    private function git(string $directory, string ...$arguments): string
    {
        return new Process(['git', ...$arguments], $directory)->mustRun()->getOutput();
    }

    private function commit(string $content): string
    {
        $source = $this->folder.'/source';
        new Filesystem()->dumpFile($source.'/src/Cart.php', $content);
        $this->git($source, 'add', '--all');
        $this->git($source, ...self::IDENTITY, ...['commit', '--quiet', '-m', 'Change the cart']);

        return trim($this->git($source, 'rev-parse', 'HEAD'));
    }

    /**
     * @param Closure(int): int $change
     */
    private function changeModes(string $root, Closure $change): void
    {
        if ('' === $root || !is_dir($root)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ([$root, ...array_keys(iterator_to_array($entries))] as $path) {
            chmod($path, $change(fileperms($path) & 0o7777));
        }
    }
}
