<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\Contract;

use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Platform\Contract\RedactedSpans;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HeldLogin::class)]
#[UsesClass(RedactedSpans::class)]
final class HeldLoginTest extends TestCase
{
    #[TestWith(['PLANT-Login.x:443', '[redacted].x:443'], 'as it is')]
    #[TestWith(['plant-login.x:443', '[redacted].x:443'], 'in lower case')]
    #[TestWith(['http://x/PLANT%2dLogin/a%20b', 'http://x/[redacted]/a%20b'], 'with an encoded byte')]
    #[TestWith(['http://x/%50%4C%41%4E%54%2D%4C%6F%67%69%6E', 'http://x/[redacted]'], 'encoded as a whole')]
    #[TestWith(['PLANT-Login@PLANT-Login', '[redacted]@[redacted]'], 'twice')]
    public function testTheLoginIsRedactedFromAnAddressHoweverItIsSpelledThere(string $address, string $redacted): void
    {
        self::assertSame($redacted, new HeldLogin('PLANT-Login')->redactedIn($address));
    }

    // Cases of their own, because decoding the whole address takes the first letters of the login as part of the encoded byte before it.
    #[TestWith(['eyJhbGciOi', 'http://x/a%3eyJhbGciOi/b', 'http://x/a%3[redacted]/b'], 'after a percent sign and a digit')]
    #[TestWith(['eyJhbGciOi', 'http://x/a%3EYJHBGCIOI/b', 'http://x/a%3[redacted]/b'], 'in upper case')]
    #[TestWith(['ab-login', 'http://x/%ab-login', 'http://x/%[redacted]'], 'right after a percent sign')]
    #[TestWith(['eyJhbGciOi', 'http://x/%3eyJhbGciOi/%65yJhbGciOi', 'http://x/%3[redacted]/[redacted]'], 'beside an encoded one')]
    #[TestWith(['eyJhbGciOi', 'http://x/%3ey%4AhbGciOi', 'http://x/%3[redacted]'], 'with a later byte encoded')]
    #[TestWith(['eyJhbGciOi', 'http://x/%3EY%4a%68BGCIO%69/b', 'http://x/%3[redacted]/b'], 'with several bytes encoded, in upper case')]
    #[TestWith(['eyJhbGciOi', 'http://x/%%65yJhbGciOi', 'http://x/%[redacted]'], 'with its first byte encoded')]
    #[TestWith(['ab-login', 'http://x/%ab%2Dlogin', 'http://x/%[redacted]'], 'right after a percent sign, with an encoded byte')]
    #[TestWith(['a%2db', 'http://x/a%2db/a%252db/a-b', 'http://x/[redacted]/[redacted]/a-b'], 'that holds a percent sign itself')]
    public function testALoginAfterAStrayPercentSignIsRedacted(string $login, string $address, string $redacted): void
    {
        self::assertSame($redacted, new HeldLogin($login)->redactedIn($address));
    }

    #[TestWith(['outside.example:443'])]
    #[TestWith(['http://outside.example/PLANT-Logi%20n%'])]
    #[TestWith(['http://outside.example/PLANT-Logi%6'])]
    #[TestWith(['http://outside.example/PLANT-Logi%6g'])]
    #[TestWith([''])]
    public function testAnAddressWithoutTheLoginStaysAsItIs(string $address): void
    {
        self::assertSame($address, new HeldLogin('PLANT-Login')->redactedIn($address));
    }

    public function testEachValueOfALoginIsRedactedWithoutTheLineEndItsFileHas(): void
    {
        self::assertSame('http://x/[redacted]/[redacted]', new HeldLogin("PLANT-first\n", 'PLANT-second')->redactedIn('http://x/PLANT-first/PLANT-second'));
    }

    public function testAnEmptyValueRedactsNothing(): void
    {
        self::assertSame('outside.example:443', new HeldLogin('', "\n")->redactedIn('outside.example:443'));
    }

    public function testADumpOfTheLoginShowsNoneOfItsValues(): void
    {
        self::assertStringNotContainsStringIgnoringCase('PLANT', print_r(new HeldLogin('PLANT-Login'), true));
    }
}
