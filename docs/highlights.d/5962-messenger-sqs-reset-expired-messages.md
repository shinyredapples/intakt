## Found in the beta

| Messenger, Amazon SQS transport: `Connection::reset()`, which also runs when a worker stops, releases buffered messages whose visibility timeout has ended, also when another worker holds them; on a FIFO queue it throws instead | in progress | #5962, `upstream/messenger-sqs-reset-releases-expired-messages/` | partly fixed upstream by `symfony/symfony#70539`, merged (7.4, not released); for the default, a documentation pull request, `symfony/symfony-docs#23863`, is open (checked 2026-12-28); Intakt does not use this transport, so it is not affected |
