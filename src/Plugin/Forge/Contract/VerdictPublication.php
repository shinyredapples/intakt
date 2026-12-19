<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// A verdict names the head it judges, so it stands on a head that moved on; a hand-over is an answer about the change's current head only, so it is published on that head alone and its status once, because a pass that catches it up may run again and again.
enum VerdictPublication: string
{
    case Verdict = 'verdict';
    case HandOver = 'hand_over';
}
