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
        yield 'the 192.168/16 range' => ['http://192.168.1.10:80/', 'private network address 192.168.1.10'];
        yield 'a quoted path' => ["'/srv/x.git'", 'machine path /srv/x.git'];
        yield 'the root-user directory' => ['HOME=/root', 'machine path /root'];
        yield 'after a colon' => ['volume:/root/data', 'machine path /root/data'];
        yield 'ending a sentence' => ['It lives in /root.', 'machine path /root'];
        yield 'at the start of the text' => ['/home/someone', 'machine path /home/someone'];
        yield 'inside the container home' => ['cd /home/ci/vendor', 'machine path /home/ci/vendor'];
        yield 'the container home and a period' => ['cat /home/ci.', 'machine path /home/ci'];
        yield 'the bare home directory' => ['HOME=/home', 'machine path /home'];
        yield 'a Markdown link target' => ['[setup](/srv/x)', 'machine path /srv/x'];
        yield 'a local file URL' => ['file:///home/x', 'machine path /home/x'];
        yield 'a quote after a parenthesis' => ['See (above). "/root/work" holds it.', 'machine path /root/work'];
        yield 'a backtick after a parenthesis' => ['See (above). `/home/x` holds it.', 'machine path /home/x'];
        yield 'a comma in a name' => ['mkdir /home/ci,backup', 'machine path /home/ci,backup'];
        yield 'an escaped space' => ['mkdir /home/ci\\ backup', 'machine path /home/ci\\'];
        yield 'an input redirection' => ['cat </srv/x', 'machine path /srv/x'];
        yield 'an output redirection' => ['echo x >/root/out', 'machine path /root/out'];
        yield 'a file URL naming localhost' => ['file://localhost/opt/x', 'machine path /opt/x'];
        yield 'an upper-case file URL' => ['FILE://LOCALHOST/srv/x', 'machine path /srv/x'];
        yield 'a plus sign' => ['mkdir /home/ci+backup', 'machine path /home/ci+backup'];
        yield 'a path in bold' => ['**/srv/data**', 'machine path /srv/data**'];
        yield 'after a semicolon' => ['ls;/root/x', 'machine path /root/x'];
        yield 'after a shell and' => ['cd x&&/opt/x', 'machine path /opt/x'];
        yield 'text after a quoted container home' => ['cd "/home/ci"/backup', 'machine path /home/ci'];
        yield 'a quote after the container home' => ["cat /home/ci'/backup'", 'machine path /home/ci'];
        yield 'a shell period' => ['sh -c \'cd "$1"\' . "/srv/x"', 'machine path /srv/x'];
        yield 'a Markdown period' => ['It is "a"."/srv/x"', 'machine path /srv/x'];
        yield 'PHP concatenation outside PHP' => ["\$root.'/home/x'", 'machine path /home/x'];
        yield 'a colon after the container home' => ['mkdir /home/ci:backup/settings', 'machine path /home/ci'];
        yield 'a colon after the quoted container home' => ['mkdir "/home/ci":backup/settings', 'machine path /home/ci'];
        yield 'mount options outside a tmpfs mount' => ['mkdir "/home/ci":rw', 'machine path /home/ci'];
        yield 'mount options without a comma' => ['--tmpfs /home/ci:rwexec', 'machine path /home/ci'];
        yield 'mount options with a trailing comma' => ['--tmpfs /home/ci:rw,', 'machine path /home/ci'];
        yield 'a dot segment before the root' => ['path: /./srv/example', 'machine path /srv/example'];
        yield 'redundant separators before the root' => ['path: ///srv/example', 'machine path /srv/example'];
        yield 'a parent segment before the root' => ['cd "/../root/x"', 'machine path /root/x'];
        yield 'a doubled separator before the root' => ['path: //srv/example', 'machine path /srv/example'];
        yield 'a parent segment after a directory' => ['path: /tmp/../srv/example', 'machine path /srv/example'];
        yield 'an address in Markdown emphasis' => ['Database address: _10.1.2.3_', 'private network address 10.1.2.3'];
        yield 'parent segments after a quoted name with a space' => ['cd "/tmp/build cache/../../srv/example"', 'machine path /srv/example'];
        yield 'parent segments after a name with a plus sign' => ['cd /tmp/build+cache/../../srv/example', 'machine path /srv/example'];
        yield 'a dot segment after a local file host' => ['file://localhost/./root/x', 'machine path /root/x'];
        yield 'a parent segment after a local file host' => ['file://localhost/../srv/example', 'machine path /srv/example'];
        yield 'a parent segment after an upper-case local file host' => ['FILE://LOCALHOST/tmp/../opt/x', 'machine path /opt/x'];
        yield 'a doubled separator and a dot after a local file host' => ['file://localhost//./home/x', 'machine path /home/x'];
        yield 'a parent segment after an empty file authority' => ['file:///tmp/../srv/example', 'machine path /srv/example'];
        yield 'parent segments after a colon in an unquoted value' => ['path: /tmp/cache:debug/../../srv/example', 'machine path /srv/example'];
        yield 'parent segments after an escaped space' => ['cd /tmp/build\ cache/../../srv/example', 'machine path /srv/example'];
        yield 'parent segments after a path in bold' => ['**/tmp/x/../../srv/example', 'machine path /srv/example'];
        yield 'an extra separator after a local file URL' => ['FILE://LOCALHOST//srv/example', 'machine path /srv/example'];
        yield 'a path in Markdown emphasis' => ['Backups go to _/srv/backups_.', 'machine path /srv/backups_'];
        yield 'a path in strong Markdown emphasis' => ['__/opt/x__', 'machine path /opt/x__'];
        yield 'parent segments after a path in Markdown emphasis' => ['_/tmp/x/../../srv/example_', 'machine path /srv/example_'];
        yield 'a bare root in Markdown emphasis' => ['The service directory is _/srv_.', 'machine path /srv'];
        yield 'a bare root in strong Markdown emphasis' => ['The home directory is __/home__.', 'machine path /home'];
        yield 'a bare root of an empty file authority in Markdown emphasis' => ['The service directory is _file:///srv_.', 'machine path /srv'];
        yield 'a bare root after a local file host in Markdown emphasis' => ['The service directory is _file://localhost/srv_.', 'machine path /srv'];
        yield 'a bare root after a local file host and a dot in Markdown emphasis' => ['The service directory is _file://localhost/./srv_.', 'machine path /srv'];
        yield 'a bare root after a name with a plus sign in Markdown emphasis' => ['The service directory is _/tmp/build+cache/../../srv_.', 'machine path /srv'];
        yield 'a bare root closing a Markdown emphasis phrase' => ['Open _the service directory /srv_ before restarting.', 'machine path /srv'];
        yield 'a bare root closing a strong Markdown emphasis phrase' => ['Back up __the home directory /home__ first.', 'machine path /home'];
        yield 'a bare root of an empty file authority closing a Markdown emphasis phrase' => ['Open _the service directory file:///srv_ before restarting.', 'machine path /srv'];
        yield 'a bare root closing a Markdown emphasis phrase at the end of a line' => ['Backups live in _the add-on directory /opt_', 'machine path /opt'];
        yield 'a shell default value after a colon' => ['cd "${APP_DIR:-/srv/app}"', 'machine path /srv/app'];
        yield 'a shell default value without a colon' => ['cd ${APP_DIR-/srv/app}', 'machine path /srv/app'];
    }

    #[DataProvider('refusedPhpLines')]
    public function testARefusedPathInAPhpFileIsNamed(string $source, string $named): void
    {
        $found = new MachineAddressLines($source, 'src/Sample.php')->addressesByLineNumber();

        self::assertSame([[$named]], array_values($found));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedPhpLines(): iterable
    {
        yield 'a period in a comment' => ['<?php // Run "cd" . "/srv/x"', 'machine path /srv/x'];
        yield 'a period in a nowdoc' => ["<?php\n\$s = <<<'SH'\ncd \"x\" . \"/srv/x\"\nSH;", 'machine path /srv/x'];
        yield 'a shell expression' => ['<?php $s = $label.`/srv/x`;', 'machine path /srv/x'];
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
        yield 'the documentation ranges' => ['192.0.2.10, 198.51.100.7, 203.0.113.9 and 2001:db8::1'];
        yield 'just outside the 172.16/12 range' => ['172.32.0.1 and 172.15.255.255'];
        yield 'no address' => ['10.1.2.3.4, 1.10.0.1 and 10.1.2.300'];
        yield 'a database URL logging in as root' => ['DATABASE_URL: mysql://root@db:3306/intakt'];
        yield 'a root user in a quoted URL' => ['"mariadb://root@localhost/app"'];
        yield 'a path inside a URL' => ['https://x.com/home and http://localhost/root'];
        yield 'parent segments after a web localhost' => ['https://localhost/tmp/../srv/example'];
        yield 'a root after a hyphen that follows a plain word' => ['build-/srv/x'];
        yield 'parent segments after a file URL host other than localhost' => ['file://localhostx/../srv/example'];
        yield 'a longer directory name' => ['/rootfs, /root-ca and /homes/x'];
        yield 'a relative path' => ['tests/home/x and var/srv/x'];
        yield 'a relative path under names with underscores' => ['_build/srv/x, cache_/opt/x and my_dir/home/x'];
        yield 'a root directory name with an underscore' => ['See `/srv_cache` for the working copy.'];
        yield 'a bare root after a name ending in an underscore' => ['foo_/srv_'];
        yield 'a bare root after a relative name in Markdown emphasis' => ['_docs/srv_'];
        yield 'the container home' => ['mkdir /home/ci'];
        yield 'a carriage return' => ["WORKDIR /home/ci\r\ndocs: 192.0.2.4\r"];
        yield 'the container home as a mount' => ['--tmpfs /home/ci'];
        yield 'the container home with a few mount options' => ['--tmpfs /home/ci:rw,exec,uid=1000'];
        yield 'the container home in a mount option' => ['--tmpfs /home/ci:rw,exec,uid=1000,gid=1000,mode=0755,size=3g \\'];
        yield 'the quoted container home' => ['cd "/home/ci" && ls'];
        yield 'a parent segment that stays below a directory' => ['/tmp/a/../srv/x and https://x.com/../opt'];
        yield 'a parent segment that stays below a quoted name with a space' => ['cd "/tmp/build cache/../srv/x"'];
        yield 'an address inside a word' => ['v10.1.2.3 and 10.1.2.3a'];
        yield 'dot segments inside a relative path' => ['tests/./srv/x, var/../opt/x and https://x.com///home'];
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
        yield 'a suffix after a variable' => ["<?php \$this->root.'/home/x' and \$tree . '/root'"];
        yield 'a suffix after a call or a string' => ["<?php sys_get_temp_dir().'/srv' and 'base'.'/opt'"];
        yield 'a suffix after an index' => ["<?php \$list[0] . '/home'"];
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

    #[DataProvider('linkTargetsOfAHostPath')]
    public function testALinkTargetIsRefusedAsThePathLinuxResolvesItTo(string $target): void
    {
        $found = new MachineAddressLines($target, 'link')->addressesOfOnePath();

        self::assertSame(['machine path /srv/example'], $found);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linkTargetsOfAHostPath(): iterable
    {
        yield 'a plain target' => ['/srv/example'];
        yield 'a dot segment' => ['/./srv/example'];
        yield 'redundant separators' => ['///srv/example'];
        yield 'a parent segment' => ['/tmp/../srv/example'];
    }

    public function testALinkTargetWithRedundantSeparatorsIsNoContainerPath(): void
    {
        $found = new MachineAddressLines('//home/ci', 'link')->addressesOfOnePath();

        self::assertSame(['machine path /home/ci'], $found);
    }

    public function testALinkTargetIsAlsoRefusedForTheHostPathItSpellsOut(): void
    {
        $found = new MachineAddressLines('/srv/../tmp/example', 'link')->addressesOfOnePath();

        self::assertSame(['machine path /srv/../tmp/example'], $found);
    }
}
