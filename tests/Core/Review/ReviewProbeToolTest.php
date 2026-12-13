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

    public function testAnOutputFolderThatCannotBeWrittenGivesAReadableFailureAndTheToolStaysUp(): void
    {
        new Filesystem()->remove($this->output);

        $answer = $this->answerTo([self::CALL, '{"jsonrpc":"2.0","id":2,"method":"ping"}']);

        self::assertSame(['code' => -32603, 'message' => 'the probe could not be handed to Intakt, so no probe ran'], $answer[1]['error'] ?? null);
        self::assertSame([], $answer[2]['result'] ?? null);
    }

    /**
     * @param list<string> $lines
     *
     * @return array<int, array<string, mixed>>
     */
    private function answerTo(array $lines): array
    {
        $node = new ExecutableFinder()->find('node');

        if (null === $node) {
            self::markTestSkipped('node is not on the path.');
        }

        $input = new InputStream();
        $tool = new Process([$node, self::TOOL, $this->answers, $this->output], timeout: 30);
        $tool->setInput($input);
        $tool->start();

        foreach ($lines as $line) {
            $input->write($line."\n");
        }

        while (count($this->answersIn($tool->getOutput())) < count($lines) && $tool->isRunning()) {
            $this->answerEveryNewRequest();
            $tool->checkTimeout();
            usleep(50_000);
        }

        $input->close();
        $tool->wait();

        return $this->answersIn($tool->getOutput());
    }

    // As Intakt does, once a request is in the output folder.
    private function answerEveryNewRequest(): void
    {
        foreach (glob($this->output.'/probe-*.json') ?: [] as $request) {
            $answer = $this->answers.'/answer-'.substr(basename($request, '.json'), strlen('probe-')).'.json';

            if (!file_exists($answer)) {
                file_put_contents($answer, '{"text":"the answer to this probe"}');
            }
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function answersIn(string $output): array
    {
        $answers = [];

        foreach (array_filter(explode("\n", $output)) as $line) {
            /** @var array<string, mixed> $answer */
            $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $answers[(int) $answer['id']] = $answer;
        }

        return $answers;
    }

    /**
     * @return list<string>
     */
    private function namesIn(string $folder): array
    {
        $names = array_values(array_diff((array) scandir($folder), ['.', '..']));
        sort($names);

        return $names;
    }
}
