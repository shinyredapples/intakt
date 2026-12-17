<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// The tool runs inside the review job's container, so it is tested by talking to it over stdio as the CLI does, with this test in Intakt's place.
#[CoversNothing]
final class ReviewProbeToolTest extends TestCase
{
    private const string TOOL = __DIR__.'/../../../docker/job/run-review-probe.mjs';

    private const string CALL = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"run_probe","arguments":{"name":"CartProbe.php","content":"<?php echo 1;"}}}';

    private string $answers = '';

    private string $output = '';

    public function testARestartedToolNeverReusesTheNumberOfARequestAnEarlierServerHandedOver(): void
    {
        file_put_contents($this->output.'/probe-1.json', '{"name":"OldProbe.php","content":"<?php echo 0;"}');
        file_put_contents($this->answers.'/answer-1.json', '{"text":"the answer to the earlier probe"}');

        $answer = $this->answerTo([self::CALL]);

        self::assertSame([['type' => 'text', 'text' => 'the answer to this probe']], $answer[1]['result']['content'] ?? null);
        self::assertSame(['name' => 'CartProbe.php', 'content' => '<?php echo 1;'], json_decode((string) file_get_contents($this->output.'/probe-2.json'), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('{"name":"OldProbe.php","content":"<?php echo 0;"}', file_get_contents($this->output.'/probe-1.json'));
        self::assertSame(['probe-1.json', 'probe-2.json'], $this->namesIn($this->output));
    }

    public function testANumberWithAnAnswerIsNotClaimedAgainWhenItsRequestIsGone(): void
    {
        file_put_contents($this->answers.'/answer-1.json', '{"text":"the answer to the earlier probe"}');

        $answer = $this->answerTo([self::CALL]);

        self::assertSame([['type' => 'text', 'text' => 'the answer to this probe']], $answer[1]['result']['content'] ?? null);
        self::assertSame(['probe-2.json'], $this->namesIn($this->output));
    }

    // A part file whose removal failed stays linked to the request it was linked to; the next call must not write through it.
    public function testAPartFileLeftLinkedToAnEarlierRequestIsNeverWrittenThrough(): void
    {
        $earlier = '{"name":"OldProbe.php","content":"<?php echo 0;"}';
        file_put_contents($this->output.'/probe-1.json', $earlier);
        file_put_contents($this->answers.'/answer-1.json', '{"text":"the answer to the earlier probe"}');

        $answer = $this->answerTo([self::CALL], function (int $pid): void {
            link($this->output.'/probe-1.json', $this->output.'/probe-'.$pid.'-1.part');
        });

        self::assertSame([['type' => 'text', 'text' => 'the answer to this probe']], $answer[1]['result']['content'] ?? null);
        self::assertSame($earlier, file_get_contents($this->output.'/probe-1.json'));
        self::assertSame(['name' => 'CartProbe.php', 'content' => '<?php echo 1;'], json_decode((string) file_get_contents($this->output.'/probe-2.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    // The link stands in for a removal that failed after the first request was handed over, because the test cannot make unlink fail while link succeeds.
    public function testARequestAfterOneWhosePartFileCouldNotBeRemovedLeavesThatEarlierRequestAsItWas(): void
    {
        $answer = $this->answerTo([self::CALL, str_replace(['"id":1', 'CartProbe', 'echo 1'], ['"id":2', 'TaxProbe', 'echo 2'], self::CALL)], betweenCalls: function (int $pid): void {
            link($this->output.'/probe-1.json', $this->output.'/probe-'.$pid.'-1.part');
        });

        self::assertSame([['type' => 'text', 'text' => 'the answer to this probe']], $answer[2]['result']['content'] ?? null);
        self::assertSame(['name' => 'CartProbe.php', 'content' => '<?php echo 1;'], json_decode((string) file_get_contents($this->output.'/probe-1.json'), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(['name' => 'TaxProbe.php', 'content' => '<?php echo 2;'], json_decode((string) file_get_contents($this->output.'/probe-2.json'), true, flags: JSON_THROW_ON_ERROR));
    }

    // Every request stays in the job's output, which the runner refuses as a whole past its file and byte limits, so the tool stops handing over requests after its 30th and writes nothing more.
    public function testAJobThatMadeItsThirtyRequestsIsRefusedWithoutAnotherRequestFile(): void
    {
        for ($number = 1; $number <= 30; ++$number) {
            file_put_contents($this->output.'/probe-'.$number.'.json', '{"name":"OldProbe.php","content":"<?php echo 0;"}');
            file_put_contents($this->answers.'/answer-'.$number.'.json', '{"text":"the answer to an earlier probe"}');
        }

        $answer = $this->answerTo([self::CALL, '{"jsonrpc":"2.0","id":2,"method":"ping"}']);

        self::assertSame(['code' => -32602, 'message' => 'this job has made its 30 probe requests, so no probe ran'], $answer[1]['error'] ?? null);
        self::assertSame([], $answer[2]['result'] ?? null);
        self::assertCount(60, [...$this->namesIn($this->output), ...$this->namesIn($this->answers)]);
    }

    public function testAnOutputFolderThatCannotBeWrittenGivesAReadableFailureAndTheToolStaysUp(): void
    {
        new Filesystem()->remove($this->output);

        $answer = $this->answerTo([self::CALL, '{"jsonrpc":"2.0","id":2,"method":"ping"}']);

        self::assertSame(['code' => -32603, 'message' => 'the probe could not be handed to Intakt, so no probe ran'], $answer[1]['error'] ?? null);
        self::assertSame([], $answer[2]['result'] ?? null);
    }

    protected function setUp(): void
    {
        $folder = sys_get_temp_dir().'/intakt-probe-tool-'.bin2hex(random_bytes(8));
        $this->answers = $folder.'/answers';
        $this->output = $folder.'/output';
        new Filesystem()->mkdir([$this->answers, $this->output]);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove(dirname($this->answers));
    }

    // $beforeCalls runs before the first line and $betweenCalls after each answer but the last, because a test may need the tool's process id to place a file it would write. Each line waits for the answer to the one before, so $betweenCalls sees a finished call.
    /**
     * @param list<string>               $lines
     * @param (callable(int): void)|null $beforeCalls
     * @param (callable(int): void)|null $betweenCalls
     *
     * @return array<int, array{id: int, result?: array<string, mixed>, error?: mixed}>
     */
    private function answerTo(array $lines, ?callable $beforeCalls = null, ?callable $betweenCalls = null): array
    {
        $node = new ExecutableFinder()->find('node');

        if (null === $node) {
            self::markTestSkipped('node is not on the path.');
        }

        $input = new InputStream();
        $tool = new Process([$node, self::TOOL, $this->answers, $this->output], timeout: 30);
        $tool->setInput($input);
        $tool->start();

        if (null !== $beforeCalls) {
            $beforeCalls((int) $tool->getPid());
        }

        foreach ($lines as $index => $line) {
            if (0 < $index && null !== $betweenCalls) {
                $betweenCalls((int) $tool->getPid());
            }

            $input->write($line."\n");
            $this->awaitAnswers($tool, $index + 1);
        }

        $input->close();
        $tool->wait();

        return $this->answersIn($tool->getOutput());
    }

    private function awaitAnswers(Process $tool, int $count): void
    {
        while (count($this->answersIn($tool->getOutput())) < $count && $tool->isRunning()) {
            $this->answerEveryNewRequest();
            $tool->checkTimeout();
            usleep(50_000);
        }
    }

    /**
     * @return array<int, array{id: int, result?: array<string, mixed>, error?: mixed}>
     */
    private function answersIn(string $output): array
    {
        $answers = [];

        foreach (array_filter(explode("\n", $output), static fn (string $line): bool => '' !== $line) as $line) {
            /** @var array{id: int, result?: array<string, mixed>, error?: mixed} $answer */
            $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $answers[$answer['id']] = $answer;
        }

        return $answers;
    }

    // Only once a request is there, because the tool skips a number whose answer already exists.
    private function answerEveryNewRequest(): void
    {
        foreach ($this->namesIn($this->output) as $name) {
            $answer = 1 === preg_match('/\Aprobe-([0-9]+)\.json\z/', $name, $number) ? $this->answers.'/answer-'.$number[1].'.json' : null;

            if (null !== $answer && !file_exists($answer)) {
                file_put_contents($answer, '{"text":"the answer to this probe"}');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $folder): array
    {
        $names = is_dir($folder) ? scandir($folder) : [];
        $names = array_values(array_diff(false === $names ? [] : $names, ['.', '..']));
        sort($names);

        return $names;
    }
}
