## Symfony components

| Lock (gates cache) | one check of a commit of main at a time fills the folder its analysers keep their results in, tried without waiting, so a second check of the commit runs without one; one change of the gates cache store at a time, waited for (`LockFactory`) | in progress | #5879 (part of #5220), `src/Core/HandBack/UseCase/RunCheckJob/MainGatesCache.php`, `src/Core/HandBack/Infrastructure/GatesCaches.php` |
