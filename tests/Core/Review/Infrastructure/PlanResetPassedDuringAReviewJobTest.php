<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\CliPlanReset;
use Intakt\Core\Ai\Infrastructure\CodexCliAccountErrors;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Infrastructure\CodexTokenExpired;
use Intakt\Core\Review\Infrastructure\JobAccountErrors;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use Intakt\Core\Review\Infrastructure\ReviewJobImages;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Job\OutputFiles;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\MessageBus;

// The clock moves while the job runs, because only a job that starts before a time and is read after it can mistake the day of the reset; the end is read from the ledger, because the limiter dates its windows by the system time.
#[CoversClass(ReviewJob::class)]
#[CoversClass(JobAccountErrors::class)]
#[CoversClass(CodexTokenExpired::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(CliPlanReset::class)]
#[UsesClass(CodexCliAccountErrors::class)]
final class PlanResetPassedDuringAReviewJobTest extends TestCase
{
    private const string CODEX_LIMIT = 'You\'ve hit your usage limit. Try again at %s.';

    private const string CLAUDE_CODE_LIMIT = 'You\'ve hit your %s limit · resets %s (UTC)';

    private string $folder = '';

    private InMemoryLedger $ledger;

    public function testACodexResetWrittenBeforeMidnightAndReadAfterItCoolsTheAccountForAMinuteAndNotADay(): void
    {
        $this->runAJob(Provider::Codex, sprintf(self::CODEX_LIMIT, '11:59 PM'), ['2026-12-26 23:50:00 UTC', '2026-12-27 00:00:20 UTC']);

        self::assertSame(['2026-12-27T00:01:20+00:00'], $this->cooldownEnds());
    }

    public function testACodexResetLaterOnTheDayOfTheJobStillEndsTheCooldown(): void
    {
        $this->runAJob(Provider::Codex, sprintf(self::CODEX_LIMIT, '11:59 PM'), ['2026-12-26 23:20:00 UTC', '2026-12-26 23:50:00 UTC']);

        self::assertSame(['2026-12-26T23:59:00+00:00'], $this->cooldownEnds());
    }

    #[TestWith(['weekly', '2026-12-26 09:50:00 UTC', '2026-12-27T09:30:00+00:00'], 'a weekly reset before the job started is tomorrow\'s')]
    #[TestWith(['weekly', '2026-12-26 09:20:00 UTC', '2026-12-26T10:10:00+00:00'], 'a weekly reset while the job ran may be either')]
    #[TestWith(['5-hour', '2026-12-26 09:20:00 UTC', '2026-12-26T10:01:00+00:00'], 'a 5-hour reset while the job ran has come')]
    public function testAClaudeCodeTimeThatPassedIsJudgedByTheJobsStartAndTheLimitItNames(string $limit, string $startedAt, string $until): void
    {
        $this->runAJob(Provider::ClaudeCode, sprintf(self::CLAUDE_CODE_LIMIT, $limit, '9:30am'), [$startedAt, '2026-12-26 10:00:00 UTC']);

        self::assertSame([$until], $this->cooldownEnds());
    }

    // The job's own start still counts, because the caller reads the messages again only after the refreshed login expired too.
    public function testARepeatedExpiryReadsAPlansResetByTheStartOfItsJob(): void
    {
        $clock = new MockClock('2026-12-26 23:50:00 UTC');
        $startedAt = $clock->now();
        $clock->sleep(620);
        $login = new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), 'job-login');
        $expired = new CodexTokenExpired(ReviewJobFailure::cliFailed(Provider::Codex, 1, []), $login, [sprintf(self::CODEX_LIMIT, '11:59 PM')], $startedAt);

        $this->reviewJob($clock, self::createStub(JobRunner::class))->failureAfterARepeatedExpiry($expired);

        self::assertSame(['2026-12-27T00:01:20+00:00'], $this->cooldownEnds());
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-plan-reset-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder.'/checkout');
        $this->ledger = new InMemoryLedger();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param array{string, string} $fromStartToEnd
     */
    private function runAJob(Provider $cli, string $limit, array $fromStartToEnd): void
    {
        $clock = new MockClock($fromStartToEnd[0]);
        $runner = self::createStub(JobRunner::class);
        $runner->method('run')->willReturnCallback(function () use ($clock, $cli, $limit, $fromStartToEnd): JobResult {
            $clock->modify($fromStartToEnd[1]);

            return $this->endedOn($cli, $limit);
        });

        try {
            (void) $this->reviewJob($clock, $runner)->run(new ReviewJobRequest('demo', $this->folder.'/checkout', str_repeat('a', 40), 'correctness', new ResolvedModel($cli, 'model'), 'prompt', new AccountLogin(new Account($cli, Account::DEFAULT), 'job-login')));
            self::fail('A job that ended on a spent plan was taken as an answer.');
        } catch (ReviewJobFailure) {
        }
    }

    private function endedOn(Provider $cli, string $limit): JobResult
    {
        $event = Provider::Codex === $cli
            ? ['type' => 'error', 'message' => $limit]
            : ['type' => 'result', 'is_error' => true, 'api_error' => 'usage_limit_reached', 'result' => $limit];

        return new JobResult(new JobEnd(JobCause::Exited, 0), OutputFiles::of([ReviewJob::ANSWER => json_encode($event, JSON_THROW_ON_ERROR)."\n", ReviewJob::LOG => sprintf("%1\$s started\n%1\$s exited with 1\n", $cli->value)]));
    }

    private function reviewJob(MockClock $clock, JobRunner $runner): ReviewJob
    {
        $accounts = [Provider::Codex->value => [Account::DEFAULT], Provider::ClaudeCode->value => [Account::DEFAULT]];
        $cooldowns = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, $this->ledger, new NullLogger(), StoredSerializerFactory::create(), $accounts);

        return new ReviewJob(new ReviewJobImages(['demo' => 'intakt-job/demo:review']), $runner, new Filesystem(), $clock, new CodexCliAccountErrors($cooldowns, new NullLogger()), $cooldowns, __DIR__.'/../../../../docker/job/review.sh', $this->folder.'/prompts', new ReviewProbes(new MessageBus()));
    }

    /**
     * @return list<string>
     */
    private function cooldownEnds(): array
    {
        return array_column($this->ledger->payloads(), 'until');
    }
}
