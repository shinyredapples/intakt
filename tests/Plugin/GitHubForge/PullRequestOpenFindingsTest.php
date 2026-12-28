<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Closure;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\OpenFindingsStillBeingWritten;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use Intakt\Plugin\GitHubForge\Contract\InstallationToken;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\Installation;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsSection;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsWrite;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestOpenFindings;
use Intakt\Plugin\GitHubForge\Infrastructure\RateLimitReadings;
use Intakt\Plugin\GitHubForge\Infrastructure\StoredOpenFindingsWrites;
use Intakt\Plugin\GitHubForge\Infrastructure\VerdictLocks;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

#[CoversClass(PullRequestOpenFindings::class)]
#[CoversClass(StoredOpenFindingsWrites::class)]
#[CoversClass(VerdictLocks::class)]
#[CoversClass(OpenFindingsStillBeingWritten::class)]
#[UsesClass(OpenFindingsWrite::class)]
#[UsesClass(ForgeRateLimited::class)]
#[UsesClass(OpenFindingsSection::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(ForgeCredentialsRefused::class)]
#[UsesClass(ForgeWriteFailed::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(RateLimitReadings::class)]
#[UsesClass(InstallationToken::class)]
#[UsesClass(InstallationTokenMinter::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(AppJwt::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationReadBack::class)]
#[UsesClass(InstallationReader::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(ExpectedInstallation::class)]
#[UsesClass(Installation::class)]
final class PullRequestOpenFindingsTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';
    private const string HEAD = '1111111111111111111111111111111111111111';
    private const string SECTION = '- [P2] src/Thing.php:3: The total rounds the discount down.';

    private ScriptedGitHub $github;

    public function testNoSectionLeavesThePullRequestUnread(): void
    {
        $this->github->unreachable = true;

        $this->write(null);

        self::assertSame([], $this->github->writes);
    }

    public function testASectionIsPatchedIntoTheBodyOnly(): void
    {
        $this->write(self::SECTION);

        self::assertCount(1, $this->github->writes);
        self::assertSame('PATCH https://api.github.com/repos/acme/widgets/pulls/7', $this->github->writes[0][0]);
        self::assertSame(['body'], array_keys($this->github->writes[0][1]));
        self::assertSame("Adds the thing.\n\n<!-- intakt-open-findings -->\n".self::SECTION."\n<!-- /intakt-open-findings -->", $this->github->writes[0][1]['body']);
    }

    public function testTheSectionPutsAnotherProjectsReferenceInBackticksAndLeavesAPersonsTextAroundItAsItIs(): void
    {
        $this->github->pull['body'] = 'Adds the thing, as in symfony/ai#12.';

        $this->write('- [P2] src/Thing.php:3: Same cause as symfony/symfony#68358.');

        self::assertSame("Adds the thing, as in symfony/ai#12.\n\n<!-- intakt-open-findings -->\n- [P2] src/Thing.php:3: Same cause as `symfony/symfony#68358`.\n<!-- /intakt-open-findings -->", $this->github->writes[0][1]['body'] ?? null);
    }

    public function testASecondDeliveryOfARepairedSectionWritesNothing(): void
    {
        $this->write('- [P2] src/Thing.php:3: Same cause as symfony/symfony#68358.');

        $this->write('- [P2] src/Thing.php:3: Same cause as symfony/symfony#68358.');

        self::assertCount(1, $this->github->writes);
    }

    public function testAPushRightAfterTheWriteLeavesTheWrittenBodyAlone(): void
    {
        $this->github->afterPatch = $this->pushed(...);

        $this->write(self::SECTION);

        self::assertCount(1, $this->github->writes);
        self::assertSame($this->github->writes[0][1]['body'], $this->github->pull['body'] ?? null);
    }

    public function testATextOverwrittenRightAfterTheWriteOnTheSameHeadFailsSoARetryWritesItAgain(): void
    {
        $this->github->afterPatch = $this->overwritten(...);

        $failure = $this->failureOf(self::SECTION);

        self::assertCount(1, $this->github->writes);
        self::assertStringContainsString('lost the open findings', $failure->getMessage());
    }

    public function testARetryAfterAnOverwrittenTextRecordsTheTextItFoundInPlaceOfTheEarlierOne(): void
    {
        $this->github->afterPatch = $this->overwritten(...);
        $this->failureOf(self::SECTION);
        $this->github->afterPatch = null;

        $this->write(self::SECTION);

        self::assertNull($this->recordedBefore($this->github->writes[0][1]['body']));
        self::assertSame('Adds the thing, edited from an older copy.', $this->recordedBefore($this->github->writes[1][1]['body']));
    }

    public function testAnEditBetweenTheTwoReadsIsNotOverwrittenAndARetryWritesTheSectionAroundIt(): void
    {
        $this->betweenTheReads(function (): void {
            $this->github->pull['body'] = 'Adds the thing and drops the check.';
        });

        $failure = $this->failureOf(self::SECTION);
        self::assertStringContainsString('changed right before', $failure->getMessage());
        self::assertSame([], $this->github->writes);
        $this->write(self::SECTION);

        self::assertCount(1, $this->github->writes);
        self::assertSame("Adds the thing and drops the check.\n\n".$this->marked(), $this->github->writes[0][1]['body']);
        self::assertSame('Adds the thing and drops the check.', $this->recordedBefore($this->github->writes[0][1]['body']));
    }

    public function testAPushBetweenTheTwoReadsLeavesTheTextAloneAlsoOnTheRetry(): void
    {
        $this->betweenTheReads(function (): void {
            $this->github->pull = $this->pushed($this->github->pull ?? []);
        });

        $this->failureOf(self::SECTION);
        $this->write(self::SECTION);

        self::assertSame([], $this->github->writes);
        self::assertNull($this->recordedBefore("Adds the thing.\n\n".$this->marked()));
    }

    // The person's copy is byte for byte what Intakt was about to write, so only a record taken back tells the two apart.
    public function testTheSectionAPersonInsertsBetweenTheTwoReadsIsNeverRecordedAsIntaktsOwn(): void
    {
        $inserted = "Adds the thing.\n\n".$this->marked();
        $this->betweenTheReads(function () use ($inserted): void {
            $this->github->pull['body'] = $inserted;
        });

        $this->failureOf(self::SECTION);
        $this->write(self::SECTION);

        self::assertSame([], $this->github->writes);
        self::assertNull($this->recordedBefore($inserted));
    }

    // Asked during the read that follows the record, because Intakt can still take the record back then.
    public function testTheRecordCannotBeReadUntilItsPublicationHasEnded(): void
    {
        $written = "Adds the thing.\n\n".$this->marked();
        $wait = null;

        $this->publishAsking(function () use ($written, &$wait): void {
            $wait = $this->waitFor($written);
        });

        self::assertInstanceOf(OpenFindingsStillBeingWritten::class, $wait);
        self::assertSame('Adds the thing.', $this->recordedBefore($written));
    }

    // The publication ends and takes its record back after the first look found it and before the lock is free, so the lock is taken on a record that is gone.
    public function testARecordTakenBackRightBeforeItsLockIsFreeIsAskedForAgain(): void
    {
        $store = new class extends InMemoryStore {
            /** @var ?Closure(): void */
            public ?Closure $beforeTheLock = null;

            #[Override]
            public function save(Key $key): void
            {
                ($this->beforeTheLock ?? static fn (): null => null)();
                parent::save($key);
            }
        };
        $token = $this->verdict(self::SECTION)->token;
        $writes = OpenFindingsWriteTable::inMemory(new LockFactory($store));
        $writes->record($token, 'Adds the thing.', 'Adds the thing, with the section.');
        $store->beforeTheLock = static fn () => $writes->putBack($token, null);

        try {
            $writes->descriptionBefore($token->value, 'Adds the thing, with the section.');
            self::fail('The look was expected to wait.');
        } catch (OpenFindingsStillBeingWritten) {
            self::assertNull($writes->descriptionBefore($token->value, 'Adds the thing, with the section.'));
        }
    }

    public function testAForgottenWriteNoLongerCountsAsIntaktsOwn(): void
    {
        $this->write(self::SECTION);
        $written = "Adds the thing.\n\n".$this->marked();
        self::assertSame('Adds the thing.', $this->recordedBefore($written));

        self::assertTrue($this->github->ownWrites->forget($this->verdict(self::SECTION)->token->value));

        self::assertNull($this->recordedBefore($written));
    }

    public function testForgettingSaysWhenNoWriteWasRecorded(): void
    {
        self::assertFalse($this->github->ownWrites->forget($this->verdict(self::SECTION)->token->value));
    }

    // Asked during the read that follows the record, because a publication that fails then puts back the record it found.
    public function testAWriteCannotBeForgottenUntilItsPublicationHasEnded(): void
    {
        $wait = null;

        $this->publishAsking(function () use (&$wait): void {
            try {
                $this->github->ownWrites->forget($this->verdict(self::SECTION)->token->value);
            } catch (OpenFindingsStillBeingWritten $busy) {
                $wait = $busy;
            }
        });

        self::assertInstanceOf(OpenFindingsStillBeingWritten::class, $wait);
        self::assertSame('Adds the thing.', $this->recordedBefore("Adds the thing.\n\n".$this->marked()));
    }

    public function testAnotherTextThanTheRecordedOneIsAnEditAlsoWhileThePublicationRuns(): void
    {
        $answer = 'not asked';

        $this->publishAsking(function () use (&$answer): void {
            $answer = $this->recordedBefore('Adds the thing and drops the check.');
        });

        self::assertNull($answer);
    }

    public function testAFailedSecondReadLeavesNoRecord(): void
    {
        $this->betweenTheReads(function (): void {
            $this->github->unreachable = true;
        });

        $this->failureOf(self::SECTION);

        self::assertNull($this->recordedBefore("Adds the thing.\n\n".$this->marked()));
    }

    public function testAPatchGitHubRefusedLeavesNoRecord(): void
    {
        $this->github->refuseOnce('/pulls/7', 422);

        $this->failureOf(self::SECTION);

        self::assertNull($this->recordedBefore($this->github->writes[0][1]['body']));
    }

    public function testARateLimitedPatchLeavesNoRecord(): void
    {
        $this->github->refuseOnce('/pulls/7', 429);

        try {
            $this->write(self::SECTION);
            self::fail('The write was expected to be rate limited.');
        } catch (ForgeRateLimited) {
            self::assertNull($this->recordedBefore($this->github->writes[0][1]['body']));
        }
    }

    // A 502 proves nothing, because GitHub can still store the first delivery's PATCH, here between the reads of the retry.
    public function testAnEarlierPatchThatLandsBetweenTheRetrysReadsStaysRecordedAsIntaktsOwn(): void
    {
        $this->github->refuseOnce('/pulls/7', 502);
        $this->failureOf(self::SECTION);
        $written = $this->github->writes[0][1]['body'];
        $this->betweenTheReads(function () use ($written): void {
            $this->github->pull['body'] = $written;
        });

        $this->failureOf(self::SECTION);

        self::assertCount(1, $this->github->writes);
        self::assertSame('Adds the thing.', $this->recordedBefore($written));
    }

    public function testATokenThatExpiresDuringTheReadIsNotMintedAgainBeforeTheWrite(): void
    {
        $mintedBefore = null;
        $this->github->duringPullRead = function () use (&$mintedBefore): void {
            $this->github->duringPullRead = null;
            $mintedBefore = $this->github->identityRequests();
            $this->github->passTime(7200);
        };

        $this->write(self::SECTION);

        self::assertSame([1, $mintedBefore], [count($this->github->writes), $this->github->identityRequests()]);
    }

    public function testATokenDueForRefreshIsRefreshedBeforeTheReadAndNothingIsRequestedBetweenTheReadAndTheWrite(): void
    {
        $writer = $this->github->openFindings();
        $address = PullRequestAddress::of(new ChangeId(self::PULL));
        $writer->write($address, $this->verdict(self::SECTION));
        $mintedBefore = $this->github->identityRequests();
        $mintedAtRead = null;
        $this->github->duringPullRead = function () use (&$mintedAtRead): void {
            $this->github->duringPullRead = null;
            $mintedAtRead = $this->github->identityRequests();
        };
        $this->github->passTime(7200);

        $writer->write($address, $this->verdict(self::SECTION.' Again.'));

        self::assertGreaterThan($mintedBefore, $mintedAtRead);
        self::assertSame([2, $mintedAtRead], [count($this->github->writes), $this->github->identityRequests()]);
    }

    public function testARefusedPatchFailsWithRefusedCredentialsAsItsCause(): void
    {
        $this->github->refuseOnce('/pulls/7', 401);

        $failure = $this->failureOf(self::SECTION);

        self::assertInstanceOf(ForgeCredentialsRefused::class, $failure->getPrevious());
    }

    public function testARejectedPatchKeepsTheInstallationTokenOutOfItsTraceEvenWithTraceArguments(): void
    {
        $this->github->refuseOnce('/pulls/7', 422);
        $ignored = ini_set('zend.exception_ignore_args', '0');

        try {
            $failure = $this->failureOf(self::SECTION);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignored);
        }

        $own = array_find_key($failure->getTrace(), static fn (array $frame): bool => self::class === ($frame['class'] ?? null));
        self::assertIsInt($own);
        self::assertStringContainsString('PATCH', print_r(array_slice($failure->getTrace(), 0, $own), true));
        // Not the string assertion, because its failure message would print the whole trace.
        self::assertFalse(str_contains(print_r(array_slice($failure->getTrace(), 0, $own), true), 'installation-secret'));
    }

    public function testAnUnreachableGitHubFailsWithoutChainingTheClientsException(): void
    {
        $this->github->unreachable = true;

        $failure = $this->failureOf(self::SECTION);

        self::assertNull($failure->getPrevious());
    }

    protected function setUp(): void
    {
        $this->github = new ScriptedGitHub();
        $this->github->pull = ['number' => 7, 'body' => 'Adds the thing.', 'head' => ['sha' => self::HEAD]];
    }

    /**
     * @param array<string, mixed> $pull
     *
     * @return array<string, mixed>
     */
    private function pushed(array $pull): array
    {
        return [...$pull, 'head' => ['sha' => str_repeat('2', 40)]];
    }

    /**
     * @param array<string, mixed> $pull
     *
     * @return array<string, mixed>
     */
    private function overwritten(array $pull): array
    {
        return [...$pull, 'body' => 'Adds the thing, edited from an older copy.'];
    }

    // Run once the first read's answer is fixed, so only the read after the record sees the change.
    /**
     * @param Closure(): void $change
     */
    private function betweenTheReads(Closure $change): void
    {
        $this->github->duringPullRead = function () use ($change): void {
            $this->github->duringPullRead = null;
            $change();
        };
    }

    private function marked(): string
    {
        return "<!-- intakt-open-findings -->\n".self::SECTION."\n<!-- /intakt-open-findings -->";
    }

    private function recordedBefore(mixed $written): ?string
    {
        self::assertIsString($written);

        return $this->github->ownWrites->descriptionBefore($this->verdict(self::SECTION)->token->value, $written);
    }

    private function waitFor(string $written): ?OpenFindingsStillBeingWritten
    {
        try {
            $this->recordedBefore($written);
        } catch (OpenFindingsStillBeingWritten $wait) {
            return $wait;
        }

        return null;
    }

    // Through the whole publication, because it holds the verdict lock around the write.
    /**
     * @param Closure(): void $ask
     */
    private function publishAsking(Closure $ask): void
    {
        $this->github->duringPullRead = function () use ($ask): void {
            if ($this->github->ownWrites->of($this->verdict(self::SECTION)->token) instanceof OpenFindingsWrite) {
                $this->github->duringPullRead = null;
                $ask();
            }
        };

        self::assertTrue($this->github->forge()->publishVerdict('widgets', new ChangeId(self::PULL), $this->verdict(self::SECTION)));
    }

    private function write(?string $section): void
    {
        $this->github->openFindings()->write(PullRequestAddress::of(new ChangeId(self::PULL)), $this->verdict($section));
    }

    private function verdict(?string $section): PublishedVerdict
    {
        return new PublishedVerdict(new CommitId(self::HEAD), HeadStatus::Success, 'Intakt approves this head.', null, new ReviewToken('0190a5c2-7d4e-7c3a-9b1f-2e5d8c6a4f10'), openFindings: $section);
    }

    private function failureOf(string $section): ForgeWriteFailed
    {
        try {
            $this->write($section);
        } catch (ForgeWriteFailed $failure) {
            return $failure;
        }

        self::fail('The write was expected to fail.');
    }
}
