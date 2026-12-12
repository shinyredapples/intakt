## Symfony components

| Feature | How Intakt uses it | Status | Where |
|---|---|---|---|
| Messenger `query.bus` from a review job's watcher, Filesystem `dumpFile()` for its answers | a reviewer in a review job hands a probe to the app through its output folder; at each look of the job's `JobWatcher`, `ProbeRequests` dispatches `RunProbe` on `query.bus` (read through `HandledStamp`) and writes the answer into the job's read-only probe folder with `dumpFile()`, which renames a temporary file into place, so the job's tool never reads half an answer | in progress | T58, #4555, `src/Core/Review/Infrastructure/ProbeRequests.php`, `src/Core/Review/Infrastructure/ReviewProbes.php` |
