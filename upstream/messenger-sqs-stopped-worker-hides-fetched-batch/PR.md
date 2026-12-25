Filed as `symfony/symfony#69523` on 2026-12-16 against `8.3`. The title, the commit messages and the description below are the current ones, read from GitHub on 2026-12-24. The description was replaced that day, together with the sixth commit; the title and the first five commits are the filed ones. `fix.patch` is the combined diff of the 6 commits (`4dba05a367e` to `e756a5f10cc`, on `8.3` `4eed4982205`), with a mail header added on top.

Commits (only the last one has a body):

```
[Messenger] Release the fetched messages a stopped worker did not start handling in the Amazon SQS transport
[Messenger] Count the Amazon SQS release window on the monotonic clock
[Messenger] Forget the Amazon SQS release deadline on reset and on any keepalive attempt
[Messenger] Trim the Amazon SQS release tests
[Messenger] Release fetched Amazon SQS messages on FIFO queues only
[Messenger] Rely on the receipt handle check of Amazon SQS FIFO queues to release messages

SQS refuses the expired receipt handle of a FIFO queue, so the time
window around release() is not needed. Without it, messages are also
released after a keepalive, in the second half of the visibility
timeout and without the "visibility_timeout" option.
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

`AmazonSqsReceiver` and `AmazonSqsTransport` now implement `ReleasableReceiverInterface`. On FIFO queues, the worker releases the messages it did not start by setting their visibility timeout to zero, one request per message.

AWS refuses this call on a FIFO queue once the receipt handle has expired ("The receipt handle has expired"), so a late release cannot take a message from another worker. LocalStack 3.0.2, which the CI uses, accepts it, so no integration test covers this.

Standard queues accept an expired receipt handle and make the message visible again while another worker holds it. `release()` sends nothing there, so the messages handed to the worker still wait for the visibility timeout, as before.

Releasing requires the `sqs:ChangeMessageVisibility` permission. If a release fails, the worker logs a warning and stops as usual, and the remaining messages wait for the visibility timeout, as before. When SQS answers with server errors, the retries of the default HTTP client can delay the shutdown by about 7 seconds.

Releasing does not reset the receive count, so frequently restarted workers can reach a queue's `maxReceiveCount` sooner.
