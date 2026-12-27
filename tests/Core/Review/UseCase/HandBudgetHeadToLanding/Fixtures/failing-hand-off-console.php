<?php

declare(strict_types=1);

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Review\Infrastructure\CountedRetries;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\FailedHandOffs;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\HandBudgetHeadToLanding;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\RetryFailedHandOff;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Contracts\Service\ContainerProviderInterface;

// The console entry point a parallel worker process of messenger:consume --concurrency loads for its bus. Its handler stands in for a hand-off that fails, so the order is forced: a delivery without a count is refused by the landing queue, one with a count is handed over, unless the round is "always-locked".
$handler = static function (HandBudgetHeadToLanding $message, ?FailedHandOffs $failures = null): string {
    $locked = new LockWaitTimeoutException(Exception::new(new PDOException('database is locked')), null);

    if ('always-locked' === $message->roundId) {
        throw $locked;
    }

    if (!$failures instanceof FailedHandOffs) {
        throw LandingNotChanged::of('alpha', $locked);
    }

    return sprintf('handed over after %d failure', $failures->count);
};
$container = new Container();
$container->set('messenger.routable_message_bus', new MessageBus([
    // The bound of config/packages/messenger.yaml, without its jitter, because the test sleeps just past each delay.
    new RetryFailedHandOff(new CountedRetries(new MultiplierRetryStrategy(2, 1000, 2, 60000, 0.0))),
    new HandleMessageMiddleware(new HandlersLocator([HandBudgetHeadToLanding::class => [$handler]])),
]));

return new readonly class($container) implements ContainerProviderInterface {
    public function __construct(private Container $container)
    {
    }

    public function getContainer(): Container
    {
        return $this->container;
    }
};
