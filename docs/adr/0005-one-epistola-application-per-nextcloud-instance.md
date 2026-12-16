# 5. One Epistola application per Nextcloud instance

Date: 2026-12-16

- Status: Proposed
- Related: 0003, 0004; Bridge ADR 0007, 0026

## Context

Epistola authenticates callers by API key, and a key belongs to an
**application**. The collect feed is per application. Since Suite ADR 0054, a
result submitted with one key of an application is in the feed read with any
other key of it. A restricted application sees only its own rows; an
application marked as seeing every document, or chosen as owner of
unattributed rows, sees more. The contract also warns that results of requests
with no recorded submitter "are delivered to every caller in the tenant".

Nextcloud has many users. Epistola has no idea who they are, and gives no way to
act on behalf of one.

## Decision

**One Nextcloud instance uses one Epistola application, with one static API
key.** Every user's jobs are submitted with that key. The admin configures it in
the app's admin settings: Epistola's URL, the tenant, and the key, stored as a
sensitive value.

**Requirements on the Epistola application**, stated in the admin guide and
checked where the API allows:

- **It is restricted to its own documents.** It is not marked as seeing every
  document, and it is not the owner of unattributed rows. Otherwise the feed
  holds other applications' results.
- **Nothing else collects under it.** Any other collector becomes a node of the
  same consumer and takes a share of the partitions, and those results never
  reach Nextcloud.
- **Its allowed return URLs include the Nextcloud origin**, or Epistola refuses
  interactive requests with `url-not-allowed` (ADR 0007).
- **Its key has the permissions the app uses,** as the contract's
  `x-required-permissions` states them:

  | Permission | For |
  | --- | --- |
  | `DOCUMENT_GENERATE` | submitting, collecting, deleting a downloaded document |
  | `DOCUMENT_VIEW` | job status, job items, downloading |
  | `CATALOG_VIEW` | listing catalogs |
  | `TEMPLATE_VIEW` | listing a catalog's templates, reading data contracts (ADR 0008) |

**Which user may use which templates** is decided in Nextcloud: an admin maps
Nextcloud groups to Epistola catalogs. Epistola sees one caller.

## Consequences

- Per-user Epistola accounts are not needed, and none are created.
- Epistola's own audit shows the application, not the person. Who generated
  what is visible in Nextcloud: the file's owner, its activity entry, and the
  tag (ADR 0009).
- The catalog mapping is a convenience, not a security boundary: the key can
  reach every template the application can. An organisation that needs a hard
  boundary uses a second Nextcloud instance or a second application.
- Results that do not unseal (ADR 0004) are how a misconfigured application
  shows itself. The admin page counts them.
