# 1. A Nextcloud app of its own, not a Bridge

Date: 2026-12-16

- Status: Accepted
- Related: 0002, Bridge ADR 0017

## Context

Organisations that run Nextcloud want to create documents with Epistola without
leaving it: a letter from a template, a mail merge from a spreadsheet, a
document generated when a file lands in a folder.

The Epistola Bridge already lets other systems use Epistola. It was the first
candidate home, as one more application beside `apps/stuf`,
`apps/smartdocuments` and `apps/webhook` (Bridge ADR 0017). But every Bridge
does the same job: it **speaks a protocol another system already uses**, so that
system can use Epistola without changing. StUF-DCR and SmartDocuments are wire
formats the Bridge imitates.

Nextcloud has no document protocol to imitate. Epistola would join Nextcloud as
an app, through Nextcloud's own extension points, and the Bridge would be the
initiator rather than the one answering. Little of the Bridge carries over:

- Its core (job store, idempotency, callback delivery) answers a caller who
  sends a request and waits. Here nobody sends a request; a person clicks.
- Its Kotlin Epistola client cannot run inside Nextcloud, which is PHP.
- Its Helm chart and images deploy services. A Nextcloud app is installed from
  the App Store into a running Nextcloud.

## Decision

**Epistola for Nextcloud is a product of its own, in its own repository.** It is
a Nextcloud app, and it depends on the Epistola API contract, not on the Bridge.

What the two still share is the contract, and conventions for templates: the
data shape this app prefills (ADR 0008) belongs where template authors look,
beside the Bridge's projections.

## Consequences

- The Bridge stays a set of protocol boundaries. Its scope does not grow to
  "everything that talks to Epistola".
- This app releases on Nextcloud's rhythm (App Store, signed releases, one
  release per supported Nextcloud version), not on the Bridge's.
- Nothing is reused from the Bridge's code. What took the Bridge four defects to
  learn about identifiers that leave the system is carried over as a rule
  instead (ADR 0004).
- The Bridge's webhook relay could still deliver results to this app. ADR 0003
  chose not to need it.
