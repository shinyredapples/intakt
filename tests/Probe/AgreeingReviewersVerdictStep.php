<?php

declare(strict_types=1);

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Intakt\Kernel;
use Intakt\Tests\Core\Review\UseCase\DecideRound\ScriptedDecision;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Symfony\Component\Dotenv\Dotenv;

// Run through bin/probe, because only a booted instance gives the install's scratch database the rounds and the judge_done rows are written to.
require dirname(__DIR__, 2).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$finding = static fn (string $id, Severity $severity): Finding => new Finding($id, $severity, null, null, null, 'Text of '.$id.'.', FixableBy::Developer, false, null, null);

// One wording in the file the fixture's change touches (one hunk, lines 1 to 9), because reviewers who share a defect cite neighboring lines of it.
$sharedAt = static fn (string $id, int $line): Finding => new Finding($id, Severity::P1, 'src/Thing.php', $line, null, 'The total skips the discount.', FixableBy::Developer, false, null, null);

// Two reviewers answer per role prompt and a scripted model counts its calls, because the probe runs offline and must show whether the verdict step asked a model at all.
$cases = [
    'agreeing (both request changes with the same P1 and P2)' => [
        new Verdict(Decision::Changes, [$finding('A', Severity::P1), $finding('B', Severity::P2)], [], []),
        new Verdict(Decision::Changes, [$finding('A', Severity::P1), $finding('B', Severity::P2)], [], []),
    ],
    'disagreeing (one requests changes, one approves)' => [
        new Verdict(Decision::Changes, [$finding('A', Severity::P1)], [], []),
        new Verdict(Decision::Approve, [], [], []),
    ],
    'mixed (both request changes with the same P1, one adds a P3)' => [
        new Verdict(Decision::Changes, [$finding('A', Severity::P1), $finding('C', Severity::P3)], [], []),
        new Verdict(Decision::Changes, [$finding('A', Severity::P1)], [], []),
    ],
    'agreeing (the same P1 cited at lines 3 and 5 of one hunk)' => [
        new Verdict(Decision::Changes, [$sharedAt('A', 3)], [], []),
        new Verdict(Decision::Changes, [$sharedAt('B', 5)], [], []),
    ],
    'mixed (the same P1 cited at lines 3 and 5, one adds a P3)' => [
        new Verdict(Decision::Changes, [$sharedAt('A', 3), $finding('C', Severity::P3)], [], []),
        new Verdict(Decision::Changes, [$sharedAt('B', 5)], [], []),
    ],
    'agreeing (the same P1 cited at lines 3 and 9, too far apart to be one entry)' => [
        new Verdict(Decision::Changes, [$sharedAt('A', 3)], [], []),
        new Verdict(Decision::Changes, [$sharedAt('B', 9)], [], []),
    ],
    'agreeing (the same P1 cited at lines 1 and 7, and at line 9 by the other reviewer)' => [
        new Verdict(Decision::Changes, [$sharedAt('A', 1), $sharedAt('B', 7)], [], []),
        new Verdict(Decision::Changes, [$sharedAt('C', 9)], [], []),
    ],
];

foreach ($cases as $name => [$first, $second]) {
    $fixture = new RoundFixture($container);
    $round = $fixture->start(2);
    $reviewers = new VerdictPerRole(['Look at part 1.' => $first, 'Look at part 2.' => $second]);
    foreach ($fixture->bus->messages as $message) {
        $fixture->deliver($message, $reviewers);
    }

    $model = new ScriptedDecision(new VerdictStepCall([]));
    $fixture->judge($model)(new DecideRound($round->id()->toRfc4122()));

    $done = array_values(array_filter(iterator_to_array($fixture->ledger()->readInOrder()), static fn (RecordedEvent $event): bool => LedgerEventKind::JudgeDone === $event->event->kind));
    $payload = json_decode($done[0]->event->payload, true, 16, JSON_THROW_ON_ERROR);
    assert(is_array($payload) && is_array($payload['votes']) && is_array($payload['findings']));

    echo $name.PHP_EOL;
    echo '  model calls: '.$model->calls.', asked about: '.json_encode(array_map(static fn (Finding $asked): string => $asked->id, $model->asked->findings ?? [])).PHP_EOL;
    echo '  round state: '.$fixture->round($round->id()->toRfc4122())->state()->value.PHP_EOL;
    echo '  judge_done act: '.json_encode($payload['act']).', follow_ups: '.json_encode($payload['follow_ups']).', votes: '.json_encode(array_values($payload['votes'])).', fallback: '.json_encode($payload['fallback']).', path: '.json_encode($payload['path']).PHP_EOL;
    echo '  same cause: '.json_encode((object) $payload['same_cause']).', merged: '.json_encode(array_column($payload['findings'], 'merged', 'id')).PHP_EOL;
}
