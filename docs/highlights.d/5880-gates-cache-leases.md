## Symfony components

| Lock (gates cache) | one check of a commit at a time fills the folder its analysers keep their results in, tried without waiting, so a second check of the commit runs without one; one save or lease of the gates cache store at a time, waited for; a shared read pin for each entry a check mounts (`acquireRead()`), which a removal must take exclusively (`LockFactory`, `FlockStore`) | in progress | #5879, #5880 (parts of #5220), `src/Core/HandBack/UseCase/RunCheckJob/CheckGatesCache.php`, `src/Core/HandBack/Infrastructure/GatesCaches.php` |
