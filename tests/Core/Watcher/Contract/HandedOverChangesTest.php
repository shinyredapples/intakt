<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Watcher\Contract\ChangeMentions;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Tests\Core\Git\UseCase\PushBranch\RecordingLedger;
use Intakt\Tests\Core\Review\UseCase\ReviewChange\ReadCountingLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HandedOverChanges::class)]
#[CoversClass(ChangeMentions::class)]
#[UsesClass(PayloadFields::class)]
final class HandedOverChangesTest extends TestCase
{
    private const string PULL = 'https://github.com/acme/widgets/pull/7';

    private RecordingLedger $ledger;

    public function testAChangeWithAHandOverLineOfItsProjectIsHandedToIntakt(): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', self::PULL);

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testAHandOverLineInAnotherLetterCaseNamesTheSameChange(): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', 'https://github.com/Acme/Widgets/pull/7');

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    // Because the forge reads the same pull request from each of them, so landing must not take one for a change that was never handed over.
    #[TestWith(['/'])]
    #[TestWith(['?tab=files'])]
    #[TestWith(['#discussion'])]
    public function testAnAddressWithASuffixNamesTheSameChange(string $suffix): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', self::PULL);

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', self::PULL.$suffix));
    }

    public function testAHandOverLineOfAnotherProjectDoesNotHandTheChangeOver(): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'beta', self::PULL);

        self::assertFalse($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testAHandOverLineOfAnotherChangeDoesNotHandTheChangeOver(): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', 'https://github.com/acme/widgets/pull/70');

        self::assertFalse($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testALineThatSaysTheChangeIsNotHandedOverDoesNotHandItOver(): void
    {
        $this->record(LedgerEventKind::ChangeNotHandedToIntakt, 'alpha', self::PULL);

        self::assertFalse($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testAnUnreadableLineIsSkippedForTheReadableOnes(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, '{not json'));
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', self::PULL);

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testAHandOverLineWithUnescapedSlashesNamesTheChange(): void
    {
        $this->ledger->append(new LedgerEvent(LedgerEventKind::ChangeHandedToIntakt, json_encode(['project' => 'alpha', 'change' => self::PULL], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)));

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', self::PULL));
    }

    public function testAChangeThatIsNoPullRequestIsFoundInAnotherLetterCase(): void
    {
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', 'Widgets#7');

        self::assertTrue($this->handed()->isHandedToIntakt('alpha', 'widgets#7'));
    }

    // Because the hand-over kind holds a line for every pull request the install ever handed over (#5270); the others begin with the change's number, so a mention that did not end at it would read them all.
    public function testALookupReadsOnlyTheHandOverLinesOfTheChange(): void
    {
        foreach ([...range(70, 79), ...range(700, 709)] as $number) {
            $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', 'https://github.com/acme/widgets/pull/'.$number);
        }
        $this->record(LedgerEventKind::ChangeHandedToIntakt, 'alpha', self::PULL);
        $reads = new ReadCountingLedger($this->ledger);

        self::assertTrue(new HandedOverChanges($reads)->isHandedToIntakt('alpha', self::PULL));
        self::assertSame([0, 1], [$reads->wholeKindReads, $reads->rows]);
    }

    protected function setUp(): void
    {
        $this->ledger = new RecordingLedger();
    }

    private function record(LedgerEventKind $kind, string $project, string $change): void
    {
        $this->ledger->append(new LedgerEvent($kind, json_encode(['project' => $project, 'change' => $change, 'head' => str_repeat('a', 40)], JSON_THROW_ON_ERROR)));
    }

    private function handed(): HandedOverChanges
    {
        return new HandedOverChanges($this->ledger);
    }
}
