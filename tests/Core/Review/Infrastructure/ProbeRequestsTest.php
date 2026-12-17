<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Infrastructure\ProbeRequests;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Core\Job\OutputFiles;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

#[CoversClass(ProbeRequests::class)]
#[UsesClass(ReviewProbes::class)]
#[UsesClass(JobProbes::class)]
#[UsesClass(ProbeRan::class)]
#[UsesClass(ProbeTarget::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobOutputFile::class)]
final class ProbeRequestsTest extends TestCase
{
    private const string NOW = '2026-12-12 10:00:00';

    private const string PROBE = "<?php\necho 'total: ', 1 + 2, \"\\n\";\n";

    private string $answers = '';

    /** @var list<string> */
    private array $ran = [];

    public function testEachRequestIsAnsweredInTheOrderTheToolNumberedItAndTheJobIsNeverWoundDown(): void
    {
        $watcher = $this->watcher($this->review());

        $windsDown = $watcher->shouldWindDown(OutputFiles::of(['probe-2.json' => $this->request('Second.php'), 'probe-1.json' => $this->request('First.php'), 'review.log' => '']));

        self::assertFalse($windsDown);
        self::assertSame([ProbeCanary::NAME, 'First.php', 'Second.php'], $this->ran);
        self::assertStringStartsWith('The probe First.php ran and exited with 0.', $this->answer(1));
        self::assertStringStartsWith('The probe Second.php ran and exited with 0.', $this->answer(2));
    }

    public function testARequestThatWasAnsweredIsNeverRunAgain(): void
    {
        $watcher = $this->watcher($this->review());
        $output = OutputFiles::of(['probe-1.json' => $this->request('First.php')]);

        $watcher->shouldWindDown($output);
        $watcher->shouldWindDown($output);

        self::assertSame([ProbeCanary::NAME, 'First.php'], $this->ran);
    }

    // Two calls the CLI made at once land in one look, so the second sees what the first spent and gets the refusal instead of a run.
    public function testTheSecondOfTwoRequestsInOneLookIsRefusedWhenTheFirstSpentTheLastRun(): void
    {
        $review = $this->review();
        for ($run = 0; $run < 9; ++$run) {
            $review->keepRun(new ProbeRan(new ProbeFile('Earlier.php', self::PROBE), ProbeOutcome::ran(0, '', 0.1)));
        }

        $this->watcher($review)->shouldWindDown(OutputFiles::of(['probe-1.json' => $this->request('Last.php'), 'probe-2.json' => $this->request('OneTooMany.php')]));

        self::assertSame([ProbeCanary::NAME, 'Last.php'], $this->ran);
        self::assertStringStartsWith('The review\'s probe budget is spent (0 runs', $this->answer(2));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedRequests(): iterable
    {
        yield 'no JSON' => ['{"name":', 'Syntax error'];
        yield 'a list' => ['["Cart.php", "<?php"]', 'it must be a JSON object of a name and a content, both text.'];
        yield 'an extra field' => ['{"name":"Cart.php","content":"<?php","path":"src/Cart.php"}', 'it must be a JSON object of a name and a content, both text.'];
        yield 'a content that is no text' => ['{"name":"Cart.php","content":1}', 'it must be a JSON object of a name and a content, both text.'];
        yield 'a path as its name' => ['{"name":"../src/Cart.php","content":"<?php"}', '"../src/Cart.php" is no probe name bin/probe accepts.'];
        yield 'a blank content' => ['{"name":"CartProbe.php","content":" \\n"}', 'the content is blank.'];
        yield 'a content one byte over the limit' => [json_encode(['name' => 'Cart.php', 'content' => str_repeat('a', 65537)], JSON_THROW_ON_ERROR), 'the content is over 65536 bytes.'];
    }

    #[DataProvider('refusedRequests')]
    public function testARequestThatIsNotOneProbeWithinTheLimitIsRefusedWithoutRunningAnything(string $request, string $reason): void
    {
        $this->watcher($this->review())->shouldWindDown(OutputFiles::of(['probe-1.json' => $request]));

        self::assertSame([], $this->ran);
        self::assertSame('The probe request was refused: '.$reason.' No probe ran, and there is no output.', $this->answer(1));
    }

    public function testAContentOfExactlyTheLimitRuns(): void
    {
        $this->watcher($this->review())->shouldWindDown(OutputFiles::of(['probe-1.json' => json_encode(['name' => 'Exact.php', 'content' => str_repeat('a', 65536)], JSON_THROW_ON_ERROR)]));

        self::assertSame([ProbeCanary::NAME, 'Exact.php'], $this->ran);
    }

    public function testAFileOfAnotherNameIsNoRequest(): void
    {
        $this->watcher($this->review())->shouldWindDown(OutputFiles::of(['probe-1.part' => $this->request('Half.php'), 'probe-0.json' => $this->request('Zero.php'), 'answer' => $this->request('Answer.php')]));

        self::assertSame([], $this->ran);
        self::assertSame([], array_values(array_diff((array) scandir($this->answers), ['.', '..'])));
    }

    public function testARequestAfterTheJobsDeadlineIsRefusedForWantOfTime(): void
    {
        $this->watcher($this->review(), new MockClock(self::NOW)->now())->shouldWindDown(OutputFiles::of(['probe-1.json' => $this->request('Late.php')]));

        self::assertSame([], $this->ran);
        self::assertSame('The review job has no time left for a probe. No probe ran, and there is no output.', $this->answer(1));
    }

    public function testAnAnswerThatCannotBeWrittenLeavesTheRequestUnansweredWithoutFailingTheLook(): void
    {
        new Filesystem()->remove($this->answers);
        new Filesystem()->dumpFile($this->answers, 'a file where the folder was');

        $windsDown = $this->watcher($this->review())->shouldWindDown(OutputFiles::of(['probe-1.json' => $this->request('First.php')]));

        self::assertFalse($windsDown);
        self::assertSame([ProbeCanary::NAME, 'First.php'], $this->ran);
    }

    public function testARequestWhoseAnswerCouldNotBeWrittenIsNotRunAgainAtTheNextLook(): void
    {
        new Filesystem()->remove($this->answers);
        new Filesystem()->dumpFile($this->answers, 'a file where the folder was');
        $review = $this->review();
        $watcher = $this->watcher($review);
        $output = OutputFiles::of(['probe-1.json' => $this->request('First.php')]);

        $watcher->shouldWindDown($output);
        $watcher->shouldWindDown($output);
        $watcher->shouldWindDown($output);

        self::assertSame([ProbeCanary::NAME, 'First.php'], $this->ran);
        self::assertSame(9, $review->budget()->runs);
    }

    public function testAnAnswerThatCouldNotBeWrittenIsWrittenAtALaterLookWithoutRunningTheProbeAgain(): void
    {
        new Filesystem()->remove($this->answers);
        new Filesystem()->dumpFile($this->answers, 'a file where the folder was');
        $watcher = $this->watcher($this->review());
        $output = OutputFiles::of(['probe-1.json' => $this->request('First.php')]);

        $watcher->shouldWindDown($output);
        new Filesystem()->remove($this->answers);
        new Filesystem()->mkdir($this->answers);
        $watcher->shouldWindDown($output);

        self::assertSame([ProbeCanary::NAME, 'First.php'], $this->ran);
        self::assertStringStartsWith('The probe First.php ran and exited with 0. This run is run-1.', $this->answer(1));
    }

    // The canary takes the job's last seconds, so no probe starts that the job would not outlive.
    public function testAProbeIsNotStartedWhenTheCanarySpentTheTimeTheJobHadLeft(): void
    {
        $clock = new MockClock(self::NOW);
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [function (RunProbe $run) use ($clock): ProbeOutcome {
            $clock->sleep(6);

            return $this->answered($run);
        }]]))]);

        new ProbeRequests(new ReviewProbes($bus), $this->review(), $this->answers, $clock->now()->modify('+65 seconds'), $clock)->shouldWindDown(OutputFiles::of(['probe-1.json' => $this->request('Good.php')]));

        self::assertSame([ProbeCanary::NAME], $this->ran);
        self::assertSame('The review job has no time left for a probe. No probe ran, and there is no output.', $this->answer(1));
    }

    public function testSeeingNothingNeverWindsTheJobDown(): void
    {
        self::assertFalse($this->watcher($this->review())->shouldWindDownSeeingNothing());
    }

    #[Override]
    protected function setUp(): void
    {
        $this->answers = sys_get_temp_dir().'/intakt-probe-requests-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->answers);
    }

    #[Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->answers);
    }

    private function review(): JobProbes
    {
        return new JobProbes(new ProbeTarget(new BootAt('demo', new ChangeSource('/repositories/demo', 'main'), new CommitId(str_repeat('a', 40)), ''), new CommitId(str_repeat('b', 40))));
    }

    private function watcher(JobProbes $review, ?DateTimeImmutable $deadline = null): ProbeRequests
    {
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [$this->answered(...)]]))]);
        $clock = new MockClock(self::NOW);

        return new ProbeRequests(new ReviewProbes($bus), $review, $this->answers, $deadline ?? $clock->now()->modify('+900 seconds'), $clock);
    }

    private function answered(RunProbe $run): ProbeOutcome
    {
        $this->ran[] = $run->probe->name;

        return ProbeCanary::NAME === $run->probe->name ? ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\n", 1.0) : ProbeOutcome::ran(0, 'total: 3', 1.0);
    }

    private function request(string $name): string
    {
        return json_encode(['name' => $name, 'content' => self::PROBE], JSON_THROW_ON_ERROR);
    }

    private function answer(int $number): string
    {
        $answer = json_decode(new Filesystem()->readFile($this->answers.'/answer-'.$number.'.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsString($answer['text']);

        return $answer['text'];
    }
}
