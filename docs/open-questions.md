# Open questions

What must be proven before or while building. Each names the ADR that depends
on it. Strike an item through, with the answer and where it was proven, rather
than deleting it.

## Epistola

| # | Question | ADR |
| --- | --- | --- |
| E1 | How does a collecting node identify itself: which identity headers, and how stable must the value be across cron runs? | 0003, 0006 |
| E2 | Does Suite separate collect backlogs per application yet? The contract warns that it "may not". If not, the feed carries other applications' results, and only the seal tells them apart. | 0003, 0005 |
| E3 | Does Suite implement interactive generation fully, including `returnUrl` allow-listing for a Nextcloud origin? | 0007 |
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
| N6 | Is there a supported way for an occ command to run continuously, beside the documented workers for TaskProcessing (`occ background-job:worker`)? | 0003 |
| N7 | How does a background job that runs for a minute affect other jobs on the same cron run, for the no-shell fallback? | 0003 |
| N8 | Does Forms announce new responses to other apps (an event, or a webhook)? | features |

## The spike

One throwaway setup answers most of these at once: Nextcloud in Docker Compose,
a minimal app with one file action that submits an interactive job to a local
Suite, and `occ epistola:collect` writing the PDF back. It proves E1–E3, N2, N3
and N6.
