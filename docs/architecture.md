# Architecture

Epistola for Nextcloud is a classic Nextcloud app (ADR 0002). It has three
moving parts, and none of them stores jobs.

| Part | Runs as | Does |
| --- | --- | --- |
| **Front end** | Vue, inside Files, Contacts and the app's own pages | Template picker, contact and event pickers, file actions, the page for the form, the return page |
| **Submitter** | PHP controllers and background jobs | Gathers the Nextcloud context, seals the destination, submits to Epistola |
| **Collector** | The return page's checks, a background job, or `occ epistola:collect`; one at a time (ADR 0012) | Drains Epistola's result feed and writes the PDFs |

## Flow 1: a letter, completed on the form

```
Person        Nextcloud app                          Epistola
  │ New → "Letter from template"                        │
  │──────────────▶│                                     │
  │   picks template, recipient (Contacts)              │
  │──────────────▶│ getTemplateDataContract ───────────▶│
  │               │ builds context, keeps declared fields (ADR 0008)
  │               │ seals {user, folder} → correlationId (ADR 0004)
  │               │ generateDocument(interactive: ALWAYS,│
  │               │   returnUrl: /apps/epistola/return) ▶│ awaiting-input
  │◀── /apps/epistola/form/… │ ping: may we frame it? ─▶│
  │   the form in that page, or as a page of its own (ADR 0007)
  │ completes and submits the form ────────────────────▶│ renders
  │◀── return page?epistolaRequestId=… ─────────────────│
  │──────────────▶│ status + job item; unseal; same user?│
  │   "Being generated…", then a link to the folder     │
                  │                                     │
  Collector ───── collect ────────────────────────────▶│
                  │◀── result: requestId, correlationId, documentId
                  │ unseal → user, folder               │
                  │ downloadDocument ──────────────────▶│
                  │ write PDF, tag it (ADR 0009), notify │
                  │ acknowledgeUpTo ───────────────────▶│
```

## Flow 2: a mail merge

1. A person right-clicks a spreadsheet (or picks a Tables table) and chooses a
   template.
2. The app reads the rows and builds one item per row: the row's fields plus the
   Nextcloud context. Each `correlationId` seals the user, the folder and the row
   number.
3. `generateDocumentBatch`, not interactive.
4. The collector writes each PDF as its result arrives. When the batch is
   complete, it sends one notification. A batch's completion is known from
   `getGenerationJobStatus` counts, so the collector does not keep a tally of
   its own.

Combining the PDFs into one file for printing is a later feature.

## Flow 3: automation (later)

A Flow operation, "generate with template X", is attached to a rule such as
"a JSON file is created in this folder". The JSON file is the data and the
folder is the destination. It is the same as flow 2 with one row.

## The collector

See ADR 0003 for the loop, the run modes and the handling rules. In short:

- **Epistola holds the cursor.** The collector acknowledges up to the last result
  it handled, and resumes from there after any restart.
- **The destination is in the result.** The sealed `correlationId` comes back on
  every result line.
- **The PDF is downloaded, written, tagged, and optionally deleted from
  Epistola** (`deleteDocument`), so the document does not live in two places.
- **Filenames** are built at write time from a pattern set by the admin, such as
  `{date} {template} {recipient}.pdf`, falling back to Epistola's `filename`. The
  recipient's name is not in the sealed value, which is too short for it; it is
  taken from the result's `filename`, set at submission.

## Configuration

Admin settings, stored in Nextcloud's app configuration:

| Setting | Notes |
| --- | --- |
| **Connections**: id, Epistola URL, tenant, API key, default environment, organisation details, where the form opens | A list; the first release edits one. The key is a sensitive value (ADR 0005) |
| Group mapping: connection, catalogs, environment | Which templates a group sees; not a security boundary. Not in the first release |
| Filename pattern, default folder | |
| Extra tag per template | For example "to approve" (ADR 0009) |
| Delete from Epistola after download | Default on |

The sealing key is generated when the app is enabled. It is not a setting.

## What Nextcloud stores

- App configuration: the settings above, the sealing key, and when the collector
  last ran.
- The generated PDFs, with their tags.

No job table. A job in progress exists only in Epistola.
