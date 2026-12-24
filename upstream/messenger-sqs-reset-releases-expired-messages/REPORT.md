# [Messenger][AmazonSqs] `Connection::reset()` releases buffered messages whose visibility timeout has ended, also when another worker holds them

A draft for symfony/symfony, not filed (#5962). Versions: `symfony/amazon-sqs-messenger` 6.4.51, 7.4.24, 8.2.0 and `8.3.x-dev` (`3aa21b095ad`).

## What happens

The connection receives several messages at once and buffers those it has not returned yet. `reset()`, which also runs when a worker stops, sets the visibility timeout of each buffered message to 0. It does not check whether that timeout has already ended. If it has, another worker may hold the message by then.

- **Standard queue:** SQS accepts the old receipt handle, so the message becomes visible while the other worker still handles it, and a third worker receives it too.
- **FIFO queue:** SQS refuses the old handle and `reset()` throws.

It matters when buffered messages have waited longer than the visibility timeout before the worker stops or resets, for example behind a slow handler.

In `reproduce.php`, worker A receives messages with a visibility timeout of 2 seconds, returns one and buffers the others. After 3 seconds worker B receives all of them for 60 seconds. Then A resets its connection and worker C polls: every message C gets is one B still holds.

Run it with an SQS endpoint and an autoloader that has `symfony/amazon-sqs-messenger`. `NO_RESET=1` skips the `reset()` call, as the control:

```
SQS_ENDPOINT=<host:port> php reproduce.php <autoload> std
SQS_ENDPOINT=<host:port> php reproduce.php <autoload> fifo
NO_RESET=1 SQS_ENDPOINT=<host:port> php reproduce.php <autoload> std
```

Results on AWS SQS (eu-north-1, 2026-12-24), 8.3 only:

| Queue | With `reset()` | Control without `reset()` |
| --- | --- | --- |
| standard | every buffered message taken from its holder (3 of 3 and 1 of 1; a third round had nothing buffered) | none taken |
| FIFO | "The receipt handle has expired" thrown in 3 of 3 rounds | not recorded |

Results of `reproduce.php` on emulators (2026-12-24), the same on all four versions above:

| Queue | Emulator | With `reset()` | Control without `reset()` |
| --- | --- | --- | --- |
| standard | LocalStack 3.0.2 | 4 of 4 buffered messages taken from the holder | 0 of 4 |
| FIFO | ElasticMQ 1.7.1 | 0 taken, `ReceiptHandleIsInvalidException` thrown | see below |

The runs in both tables used an earlier copy of the script: its header comment differed, and its control output also said "after A's reset()". The FIFO case was run again with the script as it is here, on ElasticMQ 1.7.1 (2026-12-24), only with 8.2.0, `symfony/messenger` 8.2.2, `async-aws/sqs` 2.9.0 and PHP 8.5.12. The first line is with `reset()`, its error message shortened here; the second is the control with `NO_RESET=1`:

```
fifo: A got 1, buffered 4; B holds 5; after A's reset() C received 0 of those; AsyncAws\Sqs\Exception\ReceiptHandleIsInvalidException: HTTP 400 returned [...]
fifo: A got 1, buffered 4; B holds 5; without A's reset() C received 0 of those; nothing thrown
```

The emulators differ on an old receipt handle: LocalStack accepts it, as AWS does on a standard queue, and ElasticMQ refuses it, as AWS does on a FIFO queue. So `std` needs LocalStack and `fifo` needs ElasticMQ.

## Expected

`reset()` leaves a message alone once another worker holds it, and does not throw because the receipt handle of a buffered message has expired.

## Effect in Intakt

None: Intakt does not use the Amazon SQS transport.

## Upstream status

- **Released versions:** fails on 6.4.51, 7.4.24 and 8.2.0 (emulators, 2026-12-24). Older branches were not tried.
- **Development branch:** fails on `8.3.x-dev` (`3aa21b095ad`, emulators, 2026-12-24), run outside Intakt's `composer.json`.
- **Existing issues:** none found (checked 2026-12-24). `symfony/symfony#50342` is a different, closed issue.
- **Pull requests:** none found (checked 2026-12-24). Searched symfony/symfony issues and pull requests: `sqs reset changeMessageVisibility`, `sqs "receipt handle has expired"`, `AmazonSqs Connection reset buffer visibility`, `sqs reset buffered messages expired`.
- **Commits and changelog:** no fix found (checked 2026-12-24). In the bridge's repository `symfony/amazon-sqs-messenger`, the commits from `v8.2.0` to `8.3` (`3aa21b095ad`) that touch `Transport/Connection.php` are one fix for a dead long-poll connection and its two merges. It does not change how `reset()` releases buffered messages. `CHANGELOG.md` is the same on both.
- **Related:** `symfony/symfony#69523` (`upstream/messenger-sqs-stopped-worker-hides-fetched-batch/`) does not cause this: the bug is in released versions, and that pull request leaves the visibility change in `reset()` as it is.
- **Decision:** draft, not filed.
- **Next step:** a fix pull request. The target branch (the lowest one that still gets bug fixes), the fix and its tests are still to be worked out in an owner session. Filing needs the owner's OK.
