## Found in the beta

| Messenger, Amazon SQS transport: `Connection::reset()`, which also runs when a worker stops, releases buffered messages whose visibility timeout has ended, also when another worker holds them; on a FIFO queue it throws instead | in progress | #5962, `upstream/messenger-sqs-reset-releases-expired-messages/` | draft, not filed (fails on 6.4.51, 7.4.24, 8.2.0 and `8.3.x-dev`, no duplicate found, checked 2026-12-24); Intakt does not use this transport, so it is not affected |
