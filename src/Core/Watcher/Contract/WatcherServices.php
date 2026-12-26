<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// The container parameter and service names of this module, so config and code never spell one twice.
final readonly class WatcherServices
{
    public const string PROJECTS = 'intakt.watcher.projects';
    public const string PULL_REQUEST_CHECK_LISTINGS = 'intakt.watcher.pull_request_check_listings';
    public const string OWNER_DECISION_READS = 'intakt.watcher.owner_decision_reads';
}
