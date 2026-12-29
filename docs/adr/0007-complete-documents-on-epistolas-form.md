# 7. Complete documents on Epistola's form

Date: 2026-12-16

- Status: Accepted (amended 2026-12-29)
- Related: 0003, 0004, 0008; Bridge ADR 0024; contract ADR 0011

## Context

Most documents a person creates in Nextcloud are not complete from what
Nextcloud knows. The sender and recipient can be filled in (ADR 0008); the
subject, the body and the decision cannot.

Epistola's interactive generation (contract ADR 0011) covers this:

1. `generateDocument` takes an `interactive` member.
2. The job waits in `awaiting-input`, and Epistola serves a form at a link that
   acts as a bearer capability.
3. Nothing renders until the person submits.
4. The browser then goes to a `returnUrl`, with `epistolaRequestId` and
   `epistolaRequestStatus` added.

The form derives from the template's data contract, with editors for arrays and
rich text, and a preview. The Bridge's SmartDocuments wizard already hands
people to it (Bridge ADR 0024). Building a form in Nextcloud would duplicate it.

Nextcloud's template creators offer a form of their own, with fields of type
`rich-text`, `checkbox`, `drop-down-list`, `picture` and `date`. That is too few
for real data contracts, and the creator expects the file at once.

## Decision

**The person completes the document on Epistola's form.**

1. The app gathers what Nextcloud knows (ADR 0008) and submits with
   `interactive.trigger = ALWAYS`, so the person reviews what was filled in.
   Unattended jobs (mail merge, drop folder) are not interactive.
2. **The browser goes to Epistola's form as a top-level page.** It is not framed
   inside Nextcloud.
3. `returnUrl` is a route of the app, `/apps/epistola/return`. It carries no
   destination and no user id. The person's Nextcloud session says who they
   are, so no cookie or token is needed, unlike the Bridge's wizard.
4. The return page asks Epistola for the job's status (`getGenerationJobStatus`)
   and shows progress. The status carries no `correlationId`, but the job's item
   does (`listGenerationJobItems`). The page unseals it, server-side, and goes
   on only if it names the user of the session. Once the job is complete it links
   to the destination folder. The PDF itself is written by the collector
   (ADR 0003).
5. A cancelled or expired form is shown as such. Nothing is written.

## Consequences

- One form, maintained in Epistola, with everything the data contract can
  express.
- The app depends on Epistola implementing interactive generation, which the
  contract marks alpha.
- Epistola must allow the Nextcloud origin for `returnUrl` (ADR 0005).
- The return page receives only Epistola's request id, which anyone could edit in
  the address bar. Unsealing the item's `correlationId` and comparing the user
  is what stops one person's return page from showing another person's job.
- The return page and the collector may both see the job finish. Only the
  collector writes; the page only links.
- Variant selection waits for the contract's planned `interactive.variantChoice`.

## Amendment, 2026-12-29

The return page no longer asks Epistola for the status of its document. It asks
Nextcloud whether the document has arrived, and that check may deliver what is
finished, for everyone (ADR 0012). Only a browser that did not start the document
makes Nextcloud ask Epistola, once, whose it is.
