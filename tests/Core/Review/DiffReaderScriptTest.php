<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// It tests a Node script, not a PHP class, so there is nothing for CoversClass to name.
#[CoversNothing]
final class DiffReaderScriptTest extends TestCase
{
    private const string READER = __DIR__.'/../../../docker/job/read-review-diff.mjs';

    private string $folder;

    public function testTheDiffReaderRefusesAnExplicitNullOrNonObjectArgumentsField(): void
    {
        $diff = $this->folder.'/null-arguments.diff';
        file_put_contents($diff, "review fixture\n");
        $requests = '';
        foreach ([[], ['arguments' => new stdClass()], ['arguments' => null], ['arguments' => ['path' => 'other.diff']], ['arguments' => []]] as $id => $arguments) {
            $requests .= json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => ['name' => 'read_diff'] + $arguments], JSON_THROW_ON_ERROR)."\n";
        }

        $reader = new Process([$this->commandNamed('node'), self::READER, $diff]);
        $reader->setInput($requests)->setTimeout(10)->mustRun();

        $codes = [];
        foreach (explode("\n", trim($reader->getOutput())) as $line) {
            $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($answer);
            $error = $answer['error'] ?? null;
            $codes[] = is_array($error) ? $error['code'] : 0;
        }
        self::assertSame([0, 0, -32602, -32602, -32602], $codes);
    }

    public function testTheDiffReaderKeepsReadingTheFileItStartedWithWhenAPipeTakesItsPathWithoutBlocking(): void
    {
        $diff = $this->folder.'/replaced.diff';
        file_put_contents($diff, "review fixture\n");
        $mkfifo = $this->commandNamed('mkfifo');

        $output = $this->readAfterSwap($diff, static function () use ($diff, $mkfifo): void {
            unlink($diff);
            new Process([$mkfifo, $diff])->mustRun();
        });

        self::assertStringContainsString('review fixture', $output);
    }

    public function testTheDiffReaderKeepsReadingTheFileItStartedWithWhenAnotherFileIsRenamedOverItsPath(): void
    {
        $diff = $this->folder.'/artifact.diff';
        file_put_contents($diff, 'supplied diff');
        file_put_contents($this->folder.'/other', 'unrelated fixture');

        $output = $this->readAfterSwap($diff, fn () => rename($this->folder.'/other', $diff));

        self::assertStringContainsString('supplied diff', $output);
        self::assertStringNotContainsString('unrelated fixture', $output);
    }

    public function testTheDiffReaderReturnsADiffLargerThanAPipeBuffer(): void
    {
        $diff = $this->folder.'/large.diff';
        $content = str_repeat("+a line of the large diff\n", 20000);
        file_put_contents($diff, $content);

        $reader = new Process([$this->commandNamed('node'), self::READER, $diff]);
        $reader->setInput('{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"read_diff"}}'."\n")->setTimeout(10)->mustRun();

        $answer = json_decode(trim($reader->getOutput()), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        $result = $answer['result'] ?? null;
        self::assertIsArray($result);
        $blocks = $result['content'] ?? null;
        self::assertIsArray($blocks);
        self::assertIsArray($blocks[0]);
        self::assertSame($content, $blocks[0]['text'] ?? null);
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/diff-reader-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function commandNamed(string $name): string
    {
        return new ExecutableFinder()->find($name) ?? self::markTestSkipped('This machine has no '.$name.'.');
    }

    private function readAfterSwap(string $diff, callable $swap): string
    {
        $input = new InputStream();
        $reader = new Process([$this->commandNamed('node'), self::READER, $diff]);
        $reader->setInput($input)->setTimeout(5);
        $input->write('{"jsonrpc":"2.0","id":1,"method":"ping"}'."\n");
        $reader->start();
        try {
            $reader->waitUntil(static fn (string $type, string $out): bool => str_contains($out, '"id":1'));
            $swap();
            $input->write('{"jsonrpc":"2.0","id":2,"method":"tools/call","params":{"name":"read_diff"}}'."\n");
            $input->close();
            $reader->wait();
        } finally {
            $reader->stop(0);
        }

        return $reader->getOutput();
    }
}
