Posted as `symfony/symfony#70596` on 2026-12-28. The text of the pull request for the commit of `fix.patch`.

---

[Messenger] Keep the stamps of a failed dispatch when consuming with --concurrency

| Q             | A
| ------------- | ---
| Branch?       | 8.2
| Bug fix?      | yes
| New feature?  | no
| Deprecations? | no
| Issues        | -
| License       | MIT

When a message has several handlers and one of them fails, the retry skips the handlers that succeeded. With `messenger:consume --concurrency`, it runs them again, so an email or a payment can go out twice.

With one handler that succeeds and one that fails, the retry skips:

```
                                    before   after
messenger:consume                   1        1
messenger:consume --concurrency=2   0        1
```

`Worker` takes the envelope from the exception, with the `HandledStamp`s and the stamps that middlewares added. `DispatchTask` sent back the envelope it had received instead. It now sends back the one from the exception, with the same rules as the serial worker:

- When a delayed message fails (`DelayedMessageHandlingException`), only the `HandledStamp`s of earlier attempts are kept.
- Non-sendable stamps that the worker process added are removed, as they already are after a success.

The result of a handler, or a stamp from a middleware, may not be serializable. A failed message then keeps the handler names without their results, and drops the stamps that cannot be serialized, so that the original error still reaches the parent process.

The three new tests fail without the change. I also compared both modes with real worker processes, for a failing handler, a failing delayed message and a result that cannot be serialized: the retry skips the same handlers in both.
