<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// A contract, because the watcher's tick is the one caller that also runs in an install that only reviews.
interface MainAudits
{
    // Records Intakt's own audit and files the blocker issue for what it found. Never throws, because an audit or a filing that failed is tried again later, and the tick's heads must not wait for it.
    public function auditWhereItsCiFails(string $project): void;
}
