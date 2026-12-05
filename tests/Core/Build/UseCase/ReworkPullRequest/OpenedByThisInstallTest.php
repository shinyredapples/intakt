<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\ReworkPullRequest;

use DateTimeImmutable;
use Intakt\Core\Build\UseCase\ReworkPullRequest\OpenedByThisInstall;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenedChange;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use Intakt\Plugin\GitHubForge\Contract\InstallationToken;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Domain\Installation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubChangeOpener;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\RateLimitReadings;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;
use Intakt\Plugin\GitHubForge\Infrastructure\SteeringIdentities;
use Intakt\Plugin\GitHubForge\Infrastructure\TrustAnswers;
use Intakt\Plugin\GitHubForge\Infrastructure\WatchedRepositories;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenedByThisInstall::class)]
#[CoversClass(GitHubChangeOpener::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(PayloadFields::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(ChangeAddress::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(ChangeText::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(OpenChange::class)]
#[UsesClass(OpenedChange::class)]
#[UsesClass(ProposedChange::class)]
#[UsesClass(RepositoryAddress::class)]
#[UsesClass(WatchedRepositories::class)]
#[UsesClass(SecretScan::class)]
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
#[UsesClass(SteeringIdentities::class)]
#[UsesClass(TrustAnswers::class)]
// Through the GitHub opener itself, so the opening the check reads is the one a push would record and not one a test typed.
final class OpenedByThisInstallTest extends TestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const array OPEN_UNDER_THE_APP = ['head' => ['ref' => 'task'], 'base' => ['ref' => 'main'], 'user' => ['login' => 'intakt[bot]', 'type' => 'Bot']];

    public function testPatchingAPullRequestAnotherInstallOfTheAppOpenedIsNoLocalCreation(): void
    {
        $github = new ScriptedGitHub();
        $github->openPulls = [['number' => 7, ...self::OPEN_UNDER_THE_APP]];
        $ledger = new InMemoryLedger();

        $patched = $this->pushAndRecord($github, $ledger);

        self::assertSame(['PATCH'], $this->methodsOf($github));
        self::assertFalse(new OpenedByThisInstall($ledger)->isOpenedHere('widgets', $this->listed($patched)));
    }

    public function testAPullRequestThisInstallPostedAndThenPatchedIsStillItsOwn(): void
    {
        $github = new ScriptedGitHub();
        $ledger = new InMemoryLedger();
        $posted = $this->pushAndRecord($github, $ledger);
        $github->openPulls = [['number' => $github->createdNumber, ...self::OPEN_UNDER_THE_APP]];

        $patched = $this->pushAndRecord($github, $ledger);

        self::assertSame(['POST', 'PATCH'], $this->methodsOf($github));
        self::assertSame($posted->id->value, $patched->id->value);
        self::assertTrue(new OpenedByThisInstall($ledger)->isOpenedHere('widgets', $this->listed($patched)));
    }

    // Recorded with the fields PushRecords writes and the opening the opener answered, because the check reads only such rows.
    private function pushAndRecord(ScriptedGitHub $github, InMemoryLedger $ledger): OpenedChange
    {
        $opened = $github->opener()->openOrUpdate(new ProposedChange('widgets', 'task', 'main', new ChangeText('T', 'B')));
        $payload = ['project' => 'widgets', 'branch' => 'task', 'head' => self::HEAD, 'change' => $opened->id->value, 'opening' => $opened->opening->value];
        self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::ChangeOpened, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());

        return $opened;
    }

    /**
     * @return list<string>
     */
    private function methodsOf(ScriptedGitHub $github): array
    {
        return array_map(static fn (array $write): string => explode(' ', $write[0])[0], $github->writes);
    }

    private function listed(OpenedChange $opened): OpenChange
    {
        return new OpenChange($opened->id, new CommitId(self::HEAD), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    }
}
