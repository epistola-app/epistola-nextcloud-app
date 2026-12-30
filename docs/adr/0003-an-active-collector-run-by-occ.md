# 3. An active collector, run by occ

Date: 2026-12-16

- Status: Accepted (amended 2026-12-29)
- Related: 0004, 0005; Bridge ADR 0026; contract `collectGenerationResults`

## Context

Epistola generates asynchronously. A finished document has to be fetched and
written into the right Nextcloud folder. The contract offers two ways to learn
that a job finished:

- **Job status** (`getGenerationJobStatus`): one request per job, or per batch,
  which reports counts of completed and failed items.
- **Result collection** (`collectGenerationResults`): one compressed NDJSON
  stream of every finished result for the caller's application. Epistola keeps
  the cursor: the collector passes `acknowledgeUpTo`, and after a restart it
  omits it and "the server resumes from the last acknowledged position". Results
  are spread over partitions; a single collector owns all of them.

Three designs were considered.

**Check status job by job, from Nextcloud's background jobs.** It needs a table
of open jobs in Nextcloud, costs a request per open job on every check, and
delivers no faster than Nextcloud's cron, typically every five minutes.

**Let the Bridge's webhook relay collect** (Bridge ADR 0026) and post a signed
event to the app. Fast and durable, but every organisation then runs a Bridge
container and its database beside Nextcloud, for one app.

**Collect from inside the app.** A collector is an active, long-running loop, and
PHP inside Nextcloud usually runs per request. But Nextcloud admins already run
periodic and permanent processes for it (the `cron.php` line, `notify_push`,
the AI task workers), and an app can add its own occ command.

## Decision

**The app collects results itself, with an occ command:**

    occ epistola:collect [--max-runtime=<seconds>]

The command loops:

1. Collect up to `limit` results.
2. For each: unseal its destination (ADR 0004), download the PDF, write it to
   the user's folder, and notify the user.
3. Acknowledge up to the last result handled. Poll again at once when
   `hasMore` is true; otherwise back off, 1 s doubling to at most 10 s, and
   reset on results.
4. Stop when `--max-runtime` has passed.

It runs in one of three ways:

| Mode | Set up by the admin | Latency |
| --- | --- | --- |
| **Every minute from cron** (the default the docs recommend): `occ epistola:collect --max-runtime=55` | One crontab line beside `cron.php` | Seconds while it runs; it recovers by itself from a crash or an upgrade |
| **Permanently**, under systemd, without `--max-runtime` | A unit file | Seconds |
| **Fallback, without shell access**: a background job that collects for a short window on each Nextcloud cron run | Nothing | One cron interval, typically five minutes |

A lock keeps two runs on one server from overlapping. On a Nextcloud with
several servers, a collector on each is harmless: Epistola spreads the
partitions over them.

**Handling rules:**

- **Acknowledge only what is handled.** A failed write stops the batch at the
  result before it. The rest is delivered again.
- **A result that can never be handled is skipped, not retried forever.** A
  destination that no longer exists (user deleted, folder gone) falls back to
  the user's root folder, or, for a deleted user, is reported to the admin. It is
  then acknowledged, so one bad result cannot block the feed.
- **A result that does not unseal is not ours.** It is counted, acknowledged and
  dropped (ADR 0005).
- **Writing is idempotent by `requestId`.** A result delivered twice produces
  one file.

## Consequences

- Nextcloud stores no jobs and polls no job. The cursor lives in Epistola.
- No Bridge component is needed beside Nextcloud.
- The PHP client must implement collection: the NDJSON stream with gzip (lz4 and
  zstd are not standard PHP extensions), acknowledgement, and the identity
  headers a collecting node sends (ADR 0006).
- The default mode needs shell access for a crontab line. Hosted Nextcloud
  without it gets the fallback and its five-minute latency.
- While no collector runs, results wait in Epistola behind the cursor. Nothing
  is lost, but nothing arrives; the admin settings page shows when the
  collector last ran.
- The interactive return page cannot wait for the collector's file. It asks
  Epistola for the job's status instead (ADR 0007).

## Amendment, 2026-12-29

**The background job is the default, and the occ command an option.** The
decision made the crontab line the default and the background job a fallback for
those without a shell. In practice the line was one more thing to set up before
anything arrived, and the fallback had not been built. Now it is
(`CollectDocuments`):

- Every run of Nextcloud's cron delivers what is waiting.
- If someone started a document in the last 15 minutes, the run goes on
  listening for four minutes. For this the app keeps one timestamp per
  connection: that a document was started, not which or by whom. It is no
  per-job state.
- It never listens in the AJAX and webcron modes, which run a job inside a page
  request.
- Nextcloud runs the job once at a time, over all its servers. Beside the occ
  command on the same server, the collector's lock makes the later one stand
  aside.

The first document after a quiet time can take until the next cron run. The
command remains for who wants every document within seconds.

The price: while it listens, the other jobs of that cron run wait, up to four
minutes. Nextcloud starts the next run after five regardless.

**A collector on each server is not harmless**, as the decision says: Epistola
can skip results when partitions move between collectors (epistola-suite#1610).
Until that is fixed, run the command on one server, the one that runs cron.

## Second amendment, 2026-12-29

ADR 0012 replaces who runs the collector, and with it most of the amendment above:

- The pages people wait on run it, one at a time per connection. No crontab line or
  service is needed for delivery within seconds.
- The background job delivers what is waiting and stops; it no longer listens.
- A lease in the database lets one process collect at a time. (Since ADR 0013: per
  server, each of which is a node to Epistola.)
- `occ epistola:collect` stays, for trying things out and delivering by hand.

Unchanged: Nextcloud stores no jobs, the cursor lives in Epistola, and a result is
acknowledged only when it is handled.
