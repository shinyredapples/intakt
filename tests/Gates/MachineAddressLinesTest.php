<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\MachineAddressLines;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MachineAddressLines::class)]
final class MachineAddressLinesTest extends TestCase
{
    #[DataProvider('refusedLines')]
    public function testARefusedAddressOrPathIsNamedWithItsLine(string $line, string $named): void
    {
        $found = new MachineAddressLines("first line\n".$line."\n", 'docs/notes.md')->addressesByLineNumber();

        self::assertSame([2 => [$named]], $found);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedLines(): iterable
    {
        yield 'the 10/8 range' => ['host: 10.1.2.3', 'private network address 10.1.2.3'];
        yield 'the 172.16/12 range' => ['host=172.20.0.5', 'private network address 172.20.0.5'];
        yield 'the 172.16/12 range at its top' => ['host 172.31.255.255', 'private network address 172.31.255.255'];
        yield 'the 192.168/16 range' => ['curl http://192.168.1.10:8080/', 'private network address 192.168.1.10'];
        yield 'a home directory' => ['cd /home/someone/work', 'machine path /home/someone/work'];
        yield 'a service directory' => ["'/srv/mirror/sample.git'", 'machine path /srv/mirror/sample.git'];
        yield 'an add-on software directory' => ['require("/opt/tool/index.js")', 'machine path /opt/tool/index.js'];
        yield 'the root-user directory alone' => ['HOME=/root', 'machine path /root'];
        yield 'inside the root-user directory' => ['path: `/root/.cache`', 'machine path /root/.cache'];
        yield 'the root-user directory after a colon' => ['volume:/root/data', 'machine path /root/data'];
        yield 'the root-user directory ending a sentence' => ['It lives in /root.', 'machine path /root'];
        yield 'a path at the start of the text' => ['/home/someone', 'machine path /home/someone'];
        yield 'a path inside the container home' => ['cd /home/ci/vendor', 'machine path /home/ci/vendor'];
        yield 'a container home with a plus sign' => ["cat '/home/ci+backup/private'", 'machine path /home/ci+backup/private'];
        yield 'a container home with a suffix after a period' => ['cat /home/ci.x', 'machine path /home/ci.x'];
        yield 'a container home ending in a period' => ['cat /home/ci.', 'machine path /home/ci'];
        yield 'a container home with a trailing period in quotes' => ["cat '/home/ci.'", 'machine path /home/ci'];
        yield 'a quoted path with a space after the container home' => ["cat '/home/ci backup/private'", 'machine path /home/ci backup/private'];
        yield 'the bare home directory' => ['HOME=/home', 'machine path /home'];
        yield 'the bare service directory' => ['WORK=/srv', 'machine path /srv'];
        yield 'the bare add-on software directory' => ['TOOLS=/opt', 'machine path /opt'];
        yield 'a Markdown link target' => ['[setup](/srv/service)', 'machine path /srv/service'];
        yield 'a later entry of a search path' => ['PATH=/bin:/opt/tools', 'machine path /opt/tools'];
        yield 'a local file URL' => ['file:///home/person/work', 'machine path /home/person/work'];
        yield 'a backtick path after a sentence' => ['Clone it. `/home/alice/project` holds the work.', 'machine path /home/alice/project'];
        yield 'a quoted path after a sentence' => ['Done. "/root/work" contains the checkout.', 'machine path /root/work'];
        yield 'a quoted path after an ellipsis' => ['and so on... "/opt/tool/bin"', 'machine path /opt/tool/bin'];
        yield 'a quote after a parenthesis' => ['See the setup step (above). "/root/work" contains the checkout.', 'machine path /root/work'];
        yield 'a backtick after a parenthesis' => ['See the setup step (above). `/home/sample/work` contains the checkout.', 'machine path /home/sample/work'];
        yield 'a quote after a bracket' => ['See the list [1]. \'/srv/sample/x\' holds it.', 'machine path /srv/sample/x'];
        yield 'a quote after a quoted word' => ['It is called "base". "/opt/sample/bin" holds it.', 'machine path /opt/sample/bin'];
        yield 'a quote after a variable' => ['Set $HOME. "/root/work" holds it.', 'machine path /root/work'];
        yield 'a comma in a name' => ['mkdir /home/ci,backup', 'machine path /home/ci,backup'];
        yield 'an escaped space' => ['mkdir /home/ci\\ backup', 'machine path /home/ci\\'];
        yield 'an input redirection' => ['cat </srv/sample/input', 'machine path /srv/sample/input'];
        yield 'an output redirection' => ['echo x >/root/out', 'machine path /root/out'];
        yield 'a file URL naming localhost' => ['file://localhost/opt/sample/input', 'machine path /opt/sample/input'];
        yield 'a file URL naming localhost in upper case' => ['FILE://LOCALHOST/srv/sample/input', 'machine path /srv/sample/input'];
        yield 'a quote after a quoted command' => ['Run "make". "/home/bob/x" is the folder.', 'machine path /home/bob/x'];
        yield 'a container home with a plus sign unquoted' => ['mkdir /home/ci+backup', 'machine path /home/ci+backup'];
        yield 'a path in bold' => ['**/srv/data** holds it', 'machine path /srv/data**'];
        yield 'a path after a semicolon' => ['ls;/root/x', 'machine path /root/x'];
        yield 'a path after a shell and' => ['cd x&&/opt/tool', 'machine path /opt/tool'];
        yield 'text after the quoted container home' => ['cd "/home/ci"/backup', 'machine path /home/ci'];
        yield 'a quote after the unquoted container home' => ["cat /home/ci'/backup'", 'machine path /home/ci'];
        yield 'a shell period before a quote' => ['sh -c \'cd "$1"\' . "/srv/x"', 'machine path /srv/x'];
        yield 'a Markdown period between quotes' => ['It is "a"."/srv/x"', 'machine path /srv/x'];
        yield 'PHP concatenation outside a PHP file' => ["\$root.'/home/x'", 'machine path /home/x'];
    }

    #[DataProvider('refusedPhpLines')]
    public function testARefusedPathInAPhpFileIsNamed(string $line, string $named): void
    {
        $found = new MachineAddressLines($line, 'src/Sample.php')->addressesByLineNumber();

        self::assertSame([1 => [$named]], $found);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedPhpLines(): iterable
    {
        yield 'a quote after a parenthesis and a period' => ['// See (above). "/root/work" holds it.', 'machine path /root/work'];
        yield 'a quote after a quoted word and a period' => ['// Run "make". "/home/bob/x" is the folder.', 'machine path /home/bob/x'];
        yield 'a quoted path' => ["\$mirror = '/srv/mirror/sample.git';", 'machine path /srv/mirror/sample.git'];
    }

    #[DataProvider('allowedLines')]
    public function testAnAllowedAddressOrPathIsNotNamed(string $line): void
    {
        self::assertSame([], new MachineAddressLines($line, 'docs/notes.md')->addressesByLineNumber());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedLines(): iterable
    {
        yield 'loopback' => ['http://127.0.0.1:8888 and localhost'];
        yield 'the first documentation range' => ['host 192.0.2.10'];
        yield 'the second documentation range' => ['host 198.51.100.7'];
        yield 'the third documentation range' => ['host 203.0.113.9'];
        yield 'the documentation range of IPv6' => ['host 2001:db8::1'];
        yield 'just above the 172.16/12 range' => ['host 172.32.0.1'];
        yield 'just below the 172.16/12 range' => ['host 172.15.255.255'];
        yield 'a number that is no address' => ['version 10.1.2.3.4 and 1.10.0.1'];
        yield 'an octet above 255' => ['10.1.2.300'];
        yield 'a database URL logging in as root' => ['DATABASE_URL: mysql://root@db:3306/intakt'];
        yield 'a root user in a quoted URL' => ['"mariadb://root@localhost/app"'];
        yield 'a path inside a URL' => ['https://example.com/home/page and https://example.com/root and http://localhost/opt/x'];
        yield 'a longer directory name' => ['/rootfs and /root-ca and /homes/x'];
        yield 'a path inside a relative path' => ['tests/home/fixture and var/srv/x'];
        yield 'the container home of the CI image' => ['WORKDIR /home/ci'];
        yield 'the container home as a command argument' => ['mkdir /home/ci'];
        yield 'a carriage return' => ["WORKDIR /home/ci\r\ndocs: 192.0.2.4\r"];
        yield 'the container home as a mount' => ['--tmpfs /home/ci'];
        yield 'the container home in a mount option' => ['--tmpfs /home/ci:rw,exec,uid=1000'];
        yield 'the quoted container home before a space' => ['cd "/home/ci" && ls'];
    }

    #[DataProvider('allowedPhpLines')]
    public function testAPhpSuffixAfterConcatenationIsNotNamedInAPhpFile(string $line): void
    {
        self::assertSame([], new MachineAddressLines($line, 'src/Sample.php')->addressesByLineNumber());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedPhpLines(): iterable
    {
        yield 'a suffix after a variable' => ["\$root.'/home/x'"];
        yield 'a suffix after PHP concatenation' => ["\$this->root.'/home/review-server-*' and \$tree . '/root'"];
        yield 'a suffix after a call or a string' => ["sys_get_temp_dir().'/srv' and 'base'.'/opt'"];
        yield 'a suffix after an index' => ["\$list[0] . '/home'"];
    }

    public function testASiblingOfTheContainerHomeIsRefused(): void
    {
        $found = new MachineAddressLines("--tmpfs /home/ci:rw\n--tmpfs /home/someone:rw\n", 'run.sh')->addressesByLineNumber();

        self::assertSame([2 => ['machine path /home/someone']], $found);
    }

    public function testEveryRefusedAddressOnALineIsNamed(): void
    {
        $found = new MachineAddressLines("10.0.0.1 and [/srv/a, /srv/b] and 192.168.0.1\r\n", 'notes.txt')->addressesByLineNumber();

        self::assertSame([1 => ['private network address 10.0.0.1', 'private network address 192.168.0.1', 'machine path /srv/a', 'machine path /srv/b']], $found);
    }
}
