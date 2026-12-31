## Symfony components

| Workflow with Messenger (a request a verdict raises) | a completed listener on the reviewer workflow's `receive` transition queues the owner request inside the transaction that stores the verdict, so the two are kept together or not at all and the forge is written later in a worker | in progress | T64 (#6089, #6318), `src/Core/Review/UseCase/PublishVerdict/QueueTheVerdictRequest.php` |
