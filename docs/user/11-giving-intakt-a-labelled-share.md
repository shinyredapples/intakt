# 11. Giving Intakt a share of your tasks

*Chapter 11 of 11 in [the Intakt user guide](README.md).*

## Two builders, one repository

Your team already has a loop that builds issues. You want Intakt to take a few of them, without both building the same one. A label decides: Intakt builds only issues that carry its eligibility label. Everything else stays with your loop.

**Builds use your Claude account.** Each one signs in with your Claude subscription. The commands it runs cannot read the login, but they can use the account while the build runs ([how a build signs in](../guide/running-one-task.md#how-a-build-signs-in)).

**Not tried with a real login yet.** Do the owner's check, step 5 of [the setup](#set-up-the-project), before the first build. Intakt does not wait for it.

## Decide what is Intakt's

1. Pick the label. It is `intakt`, unless the project's `watch` section names another `eligibility_label`. Use a name your other loop does not build from.
2. Tell your other loop to leave issues with that label alone. That is a setting of the loop, which Intakt cannot change.
3. Give each issue only one of the two labels.
4. If your loop merges into the same main, [tell Intakt its signing key](../reference/user-manual.md#running-beside-another-loop).

## Set up the project

These steps are for an install from a clone with PHP, Docker and `gitleaks` on the same machine.

1. Give Intakt [its GitHub App](../reference/user-manual.md#intakts-github-app).
2. In your [project file](09-running-it-for-a-team.md#your-project-and-its-panel), add these keys to the project. Its `tiers` must use the `claude_code` provider, [set up with its token](07-keys-providers-and-costs.md).

   ```yaml
   projects:
       alpha:
           watch: { repository: /path/to/alpha, base: main, task: Review the pull request., github: acme/alpha }
           review_job: { image: intakt-job/alpha:review }
           build: { tier: standard }
           heads_in_flight: 10
   ```

3. Check `heads_in_flight`. It counts every open pull request of the project, your loop's too, except drafts. At that number Intakt starts no new task. Left out, it equals your build slots (1 at first).
4. Build the images a build runs in:

   ```
   docker build -t intakt-egress-proxy docker/egress-proxy
   php bin/console intakt:job:build-image /path/to/alpha intakt-job/alpha:review --kind=review
   ```

5. Do [the owner's check](../architecture/job-containers.md#the-owners-check) with your own login. Its last step is your decision: whether the AI company's terms allow this use.
6. Create the key Intakt signs its commits with:

   ```
   mkdir -p var/data/keys
   ssh-keygen -t ed25519 -N '' -f var/data/keys/signing_key
   ```

7. Run `php bin/console cache:clear`.

## Check the list

```
php bin/console intakt:queue:show alpha
```

It prints the tasks Intakt would pick, in order, and the tasks it holds back, with the reason. It builds nothing.

A task is on the list when someone with write access applied the label, and its author and last editor have write access. An issue labelled `idea` never is. An issue without Intakt's label is never listed: Intakt gives it no slot and records nothing about it.

## Start the builds

1. Keep a worker running: `php bin/console messenger:consume async`.
2. Start: `php bin/console intakt:lanes:fill alpha`. It fills the free build slots for **every** project, not only the one you name. Give a project `weekly_share: 0` to keep it out.
3. A worker takes a slot, builds the task on `intakt/issue-<number>`, and opens a pull request. When the build ends, the slot takes the next task.
4. Run the fill again after you label a task while the slots are idle. Nothing sends it for you.

To follow a build, run `php bin/console intakt:ledger:events`. It shows each step and whether it passed.

## See how the week went

```
php bin/console intakt:reviewer-for-loop:task-report alpha
```

It prints one line per task for the last seven days: how often Intakt built it, how often a rework of its pull request was accepted, and how often it was handed over to a person, by cause. Totals follow. A head that was sent back and not reworked is not counted. A build that failed is not a hand-over by itself.

For a task merged in the week it also prints the cycles to merge (1 when the first pull request was merged without a rework) and the tokens the task used. The last total gives both per merged task. Intakt asks GitHub when its pull requests were merged, so the report needs the GitHub App from the setup.

To see your other loop beside Intakt, name the account that opens its pull requests:

```
php bin/console intakt:reviewer-for-loop:task-report alpha --loop='my-loop[bot]'
```

This adds the same figures for that loop, and a table with both sides. Its hand-overs and tokens are only the ones Intakt recorded while reviewing its pull requests. `at least` marks a minimum, and `not recorded` a figure the report cannot find.

The report shows no limits and no reset times. [The reference](../reference/user-manual.md#the-task-report) says exactly what is counted.

## What it does not do yet

- **No rework.** A sent-back pull request is not rebuilt on its own. You can [rework it by hand](../reference/user-manual.md#reworking-a-sent-back-pull-request).
- **Do not label an issue with an open pull request.** Its slot takes it, builds nothing and stays held.
- **A removed label keeps its slot.** If a task stops being eligible before its build starts, the slot stays held.
- **No second try.** A task that failed or was parked is not picked again. A project without `github` or a job image parks its tasks one after another.

To free a held slot, run `php bin/console intakt:lanes:release alpha <issue> "<why>"`. To stop new builds, run `php bin/console intakt:drain "tomorrow 08:00"` (UTC).

Next: back to [the user guide](README.md)
