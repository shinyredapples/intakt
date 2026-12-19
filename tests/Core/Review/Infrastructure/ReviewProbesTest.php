<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Review\Contract\BootAt;
use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeBudget;
use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\ProbeRan;
use Intakt\Core\Review\Contract\ProbeTarget;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use Intakt\Core\Review\Contract\RunProbe;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Core\Review\Infrastructure\ReviewProbes;
use Intakt\Plugin\Forge\Contract\CommitId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

#[CoversClass(ReviewProbes::class)]
#[CoversClass(JobProbes::class)]
#[CoversClass(ProbeRan::class)]
#[CoversClass(ProbeTarget::class)]
#[UsesClass(BootAt::class)]
#[UsesClass(ChangeSource::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(Evidence::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(ProbeBudget::class)]
#[UsesClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
#[UsesClass(RunProbe::class)]
#[UsesClass(Redaction::class)]
#[UsesClass(HeldCredentialRedactor::class)]
#[UsesClass(HeldCredentials::class)]
final class ReviewProbesTest extends TestCase
{
    private const string HELD = 'INTAKT_TEST_PROBE_KEY';

    // Joined, because a key block written out whole trips secret scanning.
    private const string KEY = 'PRIVATE KEY-----';
    public const string PEM = '-----BEGIN RSA '.self::KEY."\nMIIEsynthetickeybodyAAAAsynthetickeybody\n-----END RSA ".self::KEY;

    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';

    private const string MAIN = '89abcdef0123456789abcdef0123456789abcdef';

    /** @var list<RunProbe> */
    private array $dispatched = [];

    /** @var list<ProbeOutcome> */
    private array $outcomes = [];

    public function testAProbeRunsAtThePinnedHeadWithTheHarnessCommitAndItsOutputComesBackFenced(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(1, "total: 3\n", 2.0);

        $answer = $this->probes()->answer($probes = $this->review(), $this->probe(), $this->seconds(900));

        self::assertSame([ProbeCanary::NAME, 'CartProbe.php'], array_map(static fn (RunProbe $run): string => $run->probe->name, $this->dispatched));
        self::assertSame([self::HEAD, self::MAIN], [$this->dispatched[1]->at->commit->hash, $this->dispatched[1]->harness->hash]);
        self::assertStringContainsString('The probe ran and exited with 1.', $answer);
        self::assertStringNotContainsString('CartProbe', $answer);
        self::assertStringContainsString(new Fence()->wrap(UntrustedSource::ToolResult, "total: 3\n")->rendered(), $answer);
        self::assertStringContainsString('This run is run-1. To make it a finding\'s evidence, set the finding\'s "evidence" to {"probe": "run-1", "output": ""}', $answer);
        self::assertEquals(new Evidence($this->probe()->content, "total: 3\n"), $probes->shownBy('run-1')?->asEvidence(static fn (string $text): string => $text));
    }

    public function testASpentBudgetIsRefusedWithoutRunningAnything(): void
    {
        $probes = $this->review();
        for ($run = 0; $run < 10; ++$run) {
            $probes->keepRun(new ProbeRan($this->probe(), ProbeOutcome::ran(0, '', 0.1)));
        }

        $answer = $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertSame([], $this->dispatched);
        self::assertSame('The review\'s probe budget is spent (0 runs and 290 seconds left). No probe ran, and there is no output.', $answer);
    }

    public function testAProbeQueryThatThrowsIsABrokenPathThatShowsNothingAboutTheHead(): void
    {
        $this->givenTheCanaryPasses();
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertStringContainsString('The probe did not run, so there is no output of it', $answer);
        self::assertNull($probes->shownBy('run-1'));
        self::assertSame(9, $probes->budget()->runs);
    }

    // Not citable, because its output is Intakt's own message, also when the boot used the time.
    public function testATimedOutProbeIsChargedButCannotBeCited(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::timedOut('the probe ran past its 42 seconds.', 42.0);
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertStringStartsWith('The probe was stopped: the probe ran past its 42 seconds. A stopped probe is no evidence.', $answer);
        self::assertStringNotContainsString('run-1', $answer);
        self::assertNull($probes->shownBy('run-1'));
        self::assertSame(9, $probes->budget()->runs);
    }

    public function testACredentialInTheProbeOrItsOutputIsRedactedInTheAnswerAndTheKeptRun(): void
    {
        $token = 'ghp_'.str_repeat('B', 36);
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, $token."\n", 1.0);
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, new ProbeFile('Leak.php', "<?php echo '".$token."';"), $this->seconds(900));
        $evidence = $probes->shownBy('run-1')?->asEvidence(static fn (string $text): string => $text);

        self::assertStringNotContainsString($token, $answer.$evidence?->probe.$evidence?->output);
        self::assertStringContainsString(Redaction::MARKER, (string) $evidence?->output);
    }

    public function testACredentialInAProbesNameIsNeitherKeptNorShown(): void
    {
        $token = 'ghp_'.str_repeat('B', 36);
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, "total: 3\n", 1.0);
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, new ProbeFile($token.'.php', '<?php'), $this->seconds(900));

        self::assertStringStartsWith('The probe ran and exited with 0. This run is run-1.', $answer);
        self::assertStringNotContainsString($token, $answer);
        self::assertSame('RedactedName.php', $probes->shownBy('run-1')?->probe->name);
    }

    // A secret starting an 8,193-byte transcript is cut in its first byte, kept unshown, so the redaction finds it whole.
    #[TestWith(['opaqueheldvalue0123456789', ''])]
    #[TestWith(['opaqueheldvalue0123456789', 'bin/probe ran no probe to its end: '])]
    public function testACredentialTheTailCutIntoLeavesNoPartOfItInTheAnswerOrTheKeptRun(string $held, string $prefix): void
    {
        $transcript = str_pad($held."\n", 8180, 'a')."exit code: 1\n";
        $shown = '...'.substr($transcript, -8192);
        $_SERVER[self::HELD] = $held;
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ('' === $prefix ? ProbeOutcome::ran(1, $shown, 1.0) : ProbeOutcome::pathBroken($prefix.$shown, 1.0))->cutAfter($held[0], $shown);
        $probes = $this->review();

        try {
            $answer = $this->probes(redactor: new HeldCredentialRedactor(new Redaction(), new HeldCredentials([self::HELD])))->answer($probes, $this->probe(), $this->seconds(900));
        } finally {
            unset($_SERVER[self::HELD]);
        }
        $run = $probes->shownBy('run-1');
        self::assertSame('' === $prefix, $run instanceof ProbeRan);

        self::assertStringNotContainsString(substr($held, intdiv(strlen($held), 2), 8), $answer.$run?->asEvidence(static fn (string $text): string => $text)->output);
        self::assertStringContainsString(str_repeat('a', 100), $answer);
    }

    // Because the cut can split a secret, and the bytes kept before it can start with a secret's rest that no rule finds.
    #[TestWith(['opaqueheld', "value0123456789 rest\n"])]
    #[TestWith(["value0123456789\nopaqueheldvalue0123456789 ", "rest\n"])]
    public function testNoByteBeforeTheCutAndNoPartOfASecretAcrossItIsShown(string $before, string $tail): void
    {
        $outcome = ProbeOutcome::ran(0, '...'.$tail, 1.0)->cutAfter($before, '...'.$tail)->redactedBy(static fn (string $text): string => new Redaction()->redact($text, 'opaqueheldvalue0123456789'));

        self::assertStringNotContainsString('value0123', $outcome->output);
        self::assertStringEndsWith(str_ends_with($tail, " rest\n") ? Redaction::MARKER." rest\n" : "...rest\n", $outcome->output);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function heldValuesSpelledPastTheBytesKeptBeforeACut(): iterable
    {
        yield ['start'.str_repeat('/', 128).str_repeat('A', 9000), 'start'.str_repeat(str_repeat('\\', 127).'/', 128).str_repeat('A', 9000)];
        yield [str_repeat('A', 16385), str_repeat('A', 16385)];
        yield [self::PEM, self::PEM];
        yield ['opaqueheldvalue0123456789', '-----BEGIN RSA '.self::KEY."\n".str_repeat(str_repeat('A', 64)."\n", 400).'-----END RSA '.self::KEY];
    }

    // The held value is withheld whole because its start can lie before the bytes ProbeRun keeps, where no redaction finds it.
    #[DataProvider('heldValuesSpelledPastTheBytesKeptBeforeACut')]
    public function testACutOutputIsWithheldWhenAHeldValueCanBeSpelledPastTheBytesKeptBeforeTheCut(string $held, string $printed): void
    {
        $transcript = str_pad($printed."\n", 8180, 'a')."exit code: 1\n";
        $shown = '...'.substr($transcript, -8192);
        $_SERVER[self::HELD] = $held;
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(1, $shown, 1.0)->cutAfter(substr($transcript, -24580, -8192), $shown);
        $probes = $this->review();

        try {
            $answer = $this->probes(redactor: new HeldCredentialRedactor(new Redaction(), new HeldCredentials([self::HELD])))->answer($probes, $this->probe(), $this->seconds(900));
        } finally {
            unset($_SERVER[self::HELD]);
        }

        self::assertNull($probes->shownBy('run-1'));
        self::assertStringNotContainsString('AAAA', $answer);
        self::assertStringContainsString('withheld', $answer);
    }

    public function testACutOutputIsWithheldWhenTheKeyCheckCannotMatch(): void
    {
        $limits = [ini_get('pcre.jit'), ini_get('pcre.backtrack_limit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $outcome = ProbeOutcome::ran(0, '...'.str_repeat('a-', 50), 1.0)->cutAfter('x', '...'.str_repeat('a-', 50))->redactedBy(static fn (string $text): string => $text);
        } finally {
            ini_set('pcre.jit', (string) $limits[0]);
            ini_set('pcre.backtrack_limit', (string) $limits[1]);
        }

        self::assertStringEndsWith('so it is withheld.', $outcome->output);
    }

    public function testAnUncutOutputIsRedactedWhenAHeldValueIsTooLongToBeFoundAcrossACut(): void
    {
        $_SERVER[self::HELD] = 'opaqueheldvalue0123456789';
        $_SERVER[self::HELD.'_TEAM'] = str_repeat('k', 16385);
        $redactor = new HeldCredentialRedactor(new Redaction(), new HeldCredentials([self::HELD]));
        try {
            $output = ProbeOutcome::ran(0, "opaqueheldvalue0123456789\n", 1.0)->redactedWith($redactor->redact(...), $redactor)->output;
        } finally {
            unset($_SERVER[self::HELD], $_SERVER[self::HELD.'_TEAM']);
        }

        self::assertSame(Redaction::MARKER."\n", $output);
    }

    public function testAFailedCanaryRefusesTheProbeWithoutRunningItOrChargingTheBudget(): void
    {
        $this->outcomes[] = ProbeOutcome::pathBroken('no container engine');
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertSame($answer, $this->probes()->answer($probes, $this->probe(), $this->seconds(900)));
        self::assertStringContainsString('canary probe failed', $answer);
        self::assertSame([ProbeCanary::NAME], array_map(static fn (RunProbe $run): string => $run->probe->name, $this->dispatched));
        self::assertEquals(ProbeBudget::forOneReview(), $probes->budget());
        self::assertStringNotContainsString('no container engine', print_r($probes, true));
    }

    public function testACutOutputIsWithheldWhenALoginValueCanBeSpelledPastTheBytesKeptBeforeTheCut(): void
    {
        $login = new ReviewJobRequest('demo', 'checkout', self::HEAD, 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'prompt', new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), '{"tokens":{"access_token":"start'.str_repeat('/', 128).str_repeat('A', 9000).'"}}'));
        $transcript = 'start'.str_repeat(str_repeat('\\', 127).'/', 128).str_repeat('A', 9000)."\nexit code: 1\n";
        $shown = '...'.substr($transcript, -8192);
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(1, $shown, 1.0)->cutAfter(substr($transcript, -24580, -8192), $shown);

        $probes = $this->review();
        $answer = $this->probes()->forTheJobLogin($login->loginRedaction())->answer($probes, $this->probe(), $this->seconds(900));

        self::assertStringNotContainsString('AAAA', $answer);
        self::assertStringContainsString('so this run is no evidence', $answer);
        self::assertNull($probes->shownBy('run-1'));
    }

    public function testAKeyCutBeforeItsBeginLineIsWithheld(): void
    {
        $tail = "AAAA\n-----END ".self::KEY;
        self::assertStringNotContainsString('AAAA', ProbeOutcome::ran(1, $tail, 1.0)->cutAfter('x', $tail)->redactedBy(static fn (string $text): string => $text)->output);
    }

    public function testAKeyInAHeaderValueIsRedactedWhole(): void
    {
        self::assertStringNotContainsString('AAAA', ProbeOutcome::ran(1, 'Authorization: '.self::PEM, 1.0)->redactedBy(static fn (string $text): string => new Redaction()->redact($text))->output);
    }

    public function testARoundWithoutARecordedRepositoryRunsNothingAndSaysWhy(): void
    {
        self::assertStringContainsString('Intakt recorded no repository for this round', $this->probes()->answer(new JobProbes(), $this->probe(), $this->seconds(900)));
        self::assertSame([], $this->dispatched);
    }

    public function testEachRunIsAnnouncedAndCitedWithItsOwnOutput(): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, 'one', 2.5);
        $this->outcomes[] = ProbeOutcome::ran(0, 'two', 1.0);
        $probes = $this->review();

        $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertStringContainsString('This run is run-2.', $this->probes()->answer($probes, $this->probe(), $this->seconds(900)));
        self::assertSame(['one', 'two'], [$probes->shownBy('run-1')?->outcome->output, $probes->shownBy('run-2')?->outcome->output]);
    }

    // An opaque value the install holds, not the job's login, so only the injected redactor knows it.
    public function testACredentialTheInstallHoldsIsRedactedFromTheProbeItsNameTheAnswerAndTheKeptRun(): void
    {
        $held = 'opaqueheldvalue0123456789';
        $_SERVER[self::HELD] = $held;
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran(0, $held."\n", 1.0);
        $probes = $this->review();

        try {
            $answer = $this->probes(redactor: new HeldCredentialRedactor(new Redaction(), new HeldCredentials([self::HELD])))->answer($probes, new ProbeFile($held.'.php', "<?php echo '".$held."';"), $this->seconds(900));
        } finally {
            unset($_SERVER[self::HELD]);
        }
        $run = $probes->shownBy('run-1');
        self::assertInstanceOf(ProbeRan::class, $run);
        $evidence = $run->asEvidence(static fn (string $text): string => $text);

        self::assertSame('RedactedName.php', $run->probe->name);
        self::assertStringNotContainsString($held, $answer.$evidence->probe.$evidence->output.$run->probe->content);
        self::assertStringContainsString(Redaction::MARKER, $evidence->output);
    }

    #[TestWith(["exit code: 0\n"])]
    #[TestWith([" \n\texit code: 1\n"])]
    public function testASilentProbeIsChargedButShowsNothing(string $output): void
    {
        $this->givenTheCanaryPasses();
        $this->outcomes[] = ProbeOutcome::ran((int) substr(rtrim($output), -1), $output, 2.0);
        $probes = $this->review();

        $answer = $this->probes()->answer($probes, $this->probe(), $this->seconds(900));

        self::assertNull($probes->shownBy('run-1')?->asEvidence(static fn (string $text): string => $text));
        self::assertSame(9, $probes->budget()->runs);
        self::assertStringContainsString('It printed nothing that can be cited, so this run is no evidence.', $answer);
        self::assertStringNotContainsString('run-1', $answer);
    }

    public function testARunTheReviewNeverMadeShowsNothing(): void
    {
        $probes = $this->review();
        $probes->keepRun(new ProbeRan($this->probe(), ProbeOutcome::ran(0, 'one', 0.1)));

        self::assertSame([null, null, null], [$probes->shownBy('run-0'), $probes->shownBy('run-2'), $probes->shownBy('CartProbe.php')]);
    }

    private function givenTheCanaryPasses(): void
    {
        $this->outcomes[] = ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\n", 1.0);
    }

    private function probes(ArrayAdapter $budgets = new ArrayAdapter(), ?Redactor $redactor = null): ReviewProbes
    {
        return new ReviewProbes(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([RunProbe::class => [$this->answered(...)]]))]), new Fence(), $budgets, $redactor);
    }

    private function answered(RunProbe $run): ProbeOutcome
    {
        $this->dispatched[] = $run;

        return array_shift($this->outcomes) ?? throw new RuntimeException('the sandbox is gone');
    }

    private function review(): JobProbes
    {
        return new JobProbes(new ProbeTarget(new BootAt('demo', new ChangeSource('/repositories/demo', 'main'), new CommitId(self::HEAD), ''), new CommitId(self::MAIN)));
    }

    private function probe(): ProbeFile
    {
        return new ProbeFile('CartProbe.php', "<?php\necho 'total: ', 1 + 2, \"\\n\";\n");
    }

    /**
     * @return Closure(): int
     */
    private function seconds(int $left): Closure
    {
        return static fn (): int => $left;
    }
}
