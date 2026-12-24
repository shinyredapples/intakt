Filed as `symfony/symfony#69523` on 2026-12-16 against `8.3`. The title, the commit messages and the description below are the filed ones, unchanged, read from GitHub on 2026-12-24, where the description shows no edit and the head is still the filed one. `fix.patch` is the combined diff of the 5 filed commits (`4dba05a367e` to `7f75f9f99df`, on `8.3` `4eed4982205`), with a mail header added on top.

Commits (subjects only, none has a body):

```
[Messenger] Release the fetched messages a stopped worker did not start handling in the Amazon SQS transport
[Messenger] Count the Amazon SQS release window on the monotonic clock
[Messenger] Forget the Amazon SQS release deadline on reset and on any keepalive attempt
[Messenger] Trim the Amazon SQS release tests
[Messenger] Release fetched Amazon SQS messages on FIFO queues only
```

Title: `[Messenger] Release the fetched messages a stopped worker did not start handling on Amazon SQS FIFO queues`

| Q             | A
| ------------- | ---
| Branch?       | 8.3
| Bug fix?      | no
| New feature?  | yes
| Deprecations? | no
| Issues        | -
| License       | MIT

Follows #68358, as suggested there.

With `--fetch-size` greater than 1, the Amazon SQS transport hands several messages to the worker at once. If the worker stops after the first one, the others stay invisible until their visibility timeout expires. On an AWS FIFO queue (fetch size 3, `visibility_timeout=30`), the two unhandled messages reached the next worker after 30.0 s and 30.3 s before this change, and after 0.3 s and 0.6 s with it.

`AmazonSqsReceiver` and `AmazonSqsTransport` now implement `ReleasableReceiverInterface`. On FIFO queues, a fetched message is released by setting its visibility timeout to zero.

On standard queues, `release()` sends nothing, so their behavior is unchanged. SQS cannot tell whether a receipt handle still owns a delivery: on AWS SQS (eu-north-1, 2026-12-15), a visibility change with an earlier delivery's receipt handle succeeded on a standard queue and made the message visible again while another worker held it. A FIFO queue refused it ("The receipt handle has expired").

As an extra margin, a message is only released when `visibility_timeout` is configured, within the first half of that timeout since the receive request started, and before any keepalive, acknowledgement, rejection or earlier release of it. Releasing requires `sqs:ChangeMessageVisibility` and does not reset the receive count, so frequently restarted workers can reach a queue's `maxReceiveCount` sooner.
