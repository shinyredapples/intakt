<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// The tool runs inside the review job's container, so it is tested over stdio as the CLI talks to it, with this test answering in Intakt's place.
#[CoversNothing]
final class ReviewProbePartFileTest extends TestCase
{
    private const string TOOL = __DIR__.'/../../../docker/job/run-review-probe.mjs';

    private string $folder = '';

    private int $calls = 0;

    // The link stands in for a removal that failed after the first request was handed over, because the test cannot make unlink fail while link succeeds.
    public function testARequestAfterOneWhosePartFileCouldNotBeRemovedLeavesThatEarlierRequestAsItWas(): void
    {
        $node = new ExecutableFinder()->find('node');

        if (null === $node) {
            self::markTestSkipped('node is not on the path.');
        }

        $input = new InputStream();
        $tool = new Process([$node, self::TOOL, $this->folder.'/answers', $this->folder.'/output'], timeout: 30);
        $tool->setInput($input);
        $tool->start();

        $this->call($tool, $input, ['name' => 'CartProbe.php', 'content' => '<?php echo 1;']);
        link($this->folder.'/output/probe-1.json', $this->folder.'/output/probe-'.$tool->getPid().'-1.part');
        $this->call($tool, $input, ['name' => 'TaxProbe.php', 'content' => '<?php echo 2;']);
        $input->close();
        $tool->wait();

        self::assertSame(2, substr_count($tool->getOutput(), '"text":"the answer to this probe"'));
        self::assertSame(['name' => 'CartProbe.php', 'content' => '<?php echo 1;'], $this->request(1));
        self::assertSame(['name' => 'TaxProbe.php', 'content' => '<?php echo 2;'], $this->request(2));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-probe-part-'.bin2hex(random_bytes(8));
        new Filesystem()->mkdir([$this->folder.'/answers', $this->folder.'/output']);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    // Answers the request only once it is there and waits for the tool to pass the answer on, so the next call starts after this one ended.
    /**
     * @param array{name: string, content: string} $probe
     */
    private function call(Process $tool, InputStream $input, array $probe): void
    {
        $id = ++$this->calls;
        $input->write(json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'run_probe', 'arguments' => $probe]], JSON_THROW_ON_ERROR)."\n");

        while (substr_count($tool->getOutput(), "\n") < $id && $tool->isRunning()) {
            if (file_exists($this->folder.'/output/probe-'.$id.'.json') && !file_exists($this->folder.'/answers/answer-'.$id.'.json')) {
                file_put_contents($this->folder.'/answers/answer-'.$id.'.json', '{"text":"the answer to this probe"}');
            }

            $tool->checkTimeout();
            usleep(50_000);
        }
    }

    private function request(int $number): mixed
    {
        return json_decode((string) file_get_contents($this->folder.'/output/probe-'.$number.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
