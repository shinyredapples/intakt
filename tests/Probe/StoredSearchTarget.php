<?php

declare(strict_types=1);

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\SearchTargetKind;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Kernel;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\VerdictPerRole;
use Symfony\Component\Dotenv\Dotenv;

// Run through bin/probe, because only a booted instance gives the install's scratch database the round's findings are stored in.
require dirname(__DIR__, 2).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');
$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');

$missing = new Finding('A', Severity::P2, 'src/Cart.php', 12, 'Cart::discount', 'Cart::discount is not implemented.', FixableBy::Developer, false, null, null, search_target: new SearchTarget(SearchTargetKind::Name, 'Cart::discount'));
$ordinary = new Finding('B', Severity::P3, 'src/Cart.php', 20, null, 'The total is hard to read.', FixableBy::Developer, false, null, null);

$fixture = new RoundFixture($container);
$round = $fixture->start(2);
$reviewers = new VerdictPerRole([
    'Look at part 1.' => new Verdict(Decision::Changes, [$missing], [], []),
    'Look at part 2.' => new Verdict(Decision::Changes, [$ordinary], [], []),
]);
foreach ($fixture->bus->messages as $message) {
    $fixture->deliver($message, $reviewers);
}

echo 'scripted answer: '.json_encode(['finding' => 'A', 'search_target' => ['kind' => 'name', 'value' => 'Cart::discount']]).PHP_EOL;

// A fresh read, because the stored JSON in the database is what is shown, not the object in memory.
$fixture->entities->clear();
foreach ($fixture->findingStore()->reportedIn($fixture->round($round->id()->toRfc4122())) as $finding) {
    echo sprintf('stored finding %s: search_target=%s', $finding->id, json_encode($finding->search_target)).PHP_EOL;
}
