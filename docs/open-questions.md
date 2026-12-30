# Open questions

What must be proven before or while building. Each names the ADR that depends
on it. Strike an item through, with the answer and where it was proven, rather
than deleting it.

## Epistola

| # | Question | ADR |
| --- | --- | --- |
| E1 | ~~How does a collecting node identify itself: which identity headers, and how stable must the value be across cron runs?~~ With `X-EP-Node-Id`. The Suite divides the feed's 64 partitions among node ids with a consistent-hash ring (`ConsistentHashRing`), and keeps an acknowledgement cursor per partition. The app sends `<instance id>-<hostname>`: stable across cron runs on one host, distinct between hosts, so collectors on several hosts share the work. Proven in the local run, 2026-12-16. | 0003, 0006 |
| E2 | Does Suite separate collect backlogs per application yet? The contract warns that it "may not". If not, the feed carries other applications' results, and only the seal tells them apart. | 0003, 0005 |
| E3 | ~~Does Suite implement interactive generation fully, including `returnUrl` allow-listing for a Nextcloud origin?~~ Yes, in 2.2.0-rc.1: allowed per application in `applications.allowed_return_urls`. The form sent the browser back to `/apps/epistola/return/default?epistolaRequestId=…&epistolaRequestStatus=pending`, as the contract says. Proven in the local run, 2026-12-16, and with the released Suite 2.2.2, 2026-12-30. | 0007 |
| E4 | How long does a finished result stay in the feed when no collector runs, for instance during a week without cron? | 0003 |
| E5 | Can an application's key check that the application is restricted to its own documents? Bridge ADR 0026 found it cannot. | 0005 |

## Nextcloud

| # | Question | ADR |
| --- | --- | --- |
| N1 | Which Nextcloud versions to support. Template fields need 30, `listTemplateFields` needs 32, `@nextcloud/files` 4 needs 33. | 0002 |
| N2 | Does the app configuration's "sensitive" flag exist in all supported versions, and what does it protect: display, export, logs? | 0004, 0005 |
| N3 | Can a file creator in the New menu start an asynchronous, interactive flow, or does `createFromTemplate` expect the file at once? If the latter, use a New-menu entry from `@nextcloud/files` instead. | 0007 |
| N4 | Is a contacts menu provider (`OCP\Contacts\ContactsMenu\IProvider`) still how an app adds "Write letter…" to a contact? | features |
| N5 | Do the retention, file access control and Approval apps act on system tags created by another app? | 0009 |
| N6 | ~~Is there a supported way for an occ command to run continuously, beside the documented workers for TaskProcessing (`occ background-job:worker`)?~~ Not needed: `occ epistola:collect --max-runtime=280` from cron every five minutes keeps listening most of the time, and a crashed run is replaced by the next. | 0003 |
| N7 | ~~How does a background job that runs for a minute affect other jobs on the same cron run, for the no-shell fallback?~~ They wait: a run of `cron.php` takes its jobs one by one (read in 35.0.4's `CronService`). It asks for new jobs for up to 14 minutes and allows for three runs side by side, and the next run starts after five minutes regardless. The job therefore listens for four minutes at most, and only while people are creating documents. | 0003 |
| N8 | Does Forms announce new responses to other apps (an event, or a webhook)? | features |

## Found while building

Where the running Suite and the contract disagree. The app works around each,
and says where in the code. F1 and F2 were checked against the Suite's code and
reported on 2026-12-16.

| # | Finding | Where the app copes |
| --- | --- | --- |
| F1 | [epistola-suite#1596](https://github.com/epistola-app/epistola-suite/issues/1596): a defect in the Suite. `listCatalogTemplates` lists each release with a `releaseId` that is not the release's id: a UUID (`01a27b78-…`) where `listCatalogReleases` and the job's items give `z5fejasv`. Addressing a release by it answers 404, though the contract says the two are the same. | `TemplateRelease::ref()` addresses a released release by its version. A draft has no version, so prefill for a draft deployed to an environment is still exposed. |
| F2 | [epistola-contract#146](https://github.com/epistola-app/epistola-contract/issues/146): more likely the contract's to fix. An empty collect batch reports `"lastSequence": null`. The contract types it as an integer that "equals the cursor position when the batch is empty", which has no single meaning since collect is partitioned. The Suite does it on purpose, and no official client reads the field. | The app never reads `lastSequence`: it acknowledges the sequence of the last result it handled. |
| F3 | [epistola-suite#1610](https://github.com/epistola-app/epistola-suite/issues/1610), reported on 2026-12-22: a defect in the Suite. An acknowledgement also covers partitions the node takes over on that same poll, so their undelivered results are skipped. Shown by a test in the Suite; still to be validated over HTTP with real nodes. | `ResultCollector` sends each acknowledgement once, which narrows the window but does not close it. `docs/admin.md` advises one collector on a fixed hostname. |

## The spike

One throwaway setup answers most of these at once: Nextcloud in Docker Compose,
a minimal app with one file action that submits an interactive job to a local
Suite, and `occ epistola:collect` writing the PDF back. It proves E1–E3, N2, N3
and N6.
