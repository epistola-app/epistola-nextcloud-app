# 5. One Epistola application per connection

Date: 2026-12-16

- Status: Accepted (amended 2026-12-16)
- Related: 0003, 0004, 0008; Bridge ADR 0007, 0026

## Context

Epistola authenticates callers by API key, and a key belongs to an
**application**. An application belongs to exactly **one tenant**. The collect
feed is per application. Since Suite ADR 0054, a result submitted with one key
of an application is in the feed read with any other key of it. A restricted
application sees only its own rows; an application marked as seeing every
document, or chosen as owner of unattributed rows, sees more. The contract also
warns that results of requests with no recorded submitter "are delivered to
every caller in the tenant".

Nextcloud has many users. Epistola has no idea who they are, and gives no way to
act on behalf of one.

Most Nextcloud instances serve one organisation, and so one tenant. Some serve
several:

- a shared service organisation running one Nextcloud for several
  municipalities, each with its own tenant, letterhead and templates;
- a hosting provider with several customers in one instance;
- departments of one organisation with tenants of their own, possibly on
  different Suite installations.

Within a tenant, **environments** decide which catalog releases are served. A
generation request may name an `environmentKey`: without a `versionRange`, the
draft deployed to that environment renders live if there is one, otherwise the
highest release the environment serves. `listCatalogTemplates` can list only what
an environment serves. An organisation may want its testers on `acceptance`
while everyone else uses `production`, in one Nextcloud.

Supporting several tenants or environments later is expensive if "the" Epistola
is assumed everywhere: settings would need migrating, sealed destinations
already in flight would not say which tenant they belong to, and the return page
would not know which Epistola to ask. Preparing for it from the start costs
little.

## Decision

**A connection is one Epistola application:** an Epistola URL, a tenant, an API
key, an optional **default environment**, and the organisation details that go
with that tenant (ADR 0008). Every user's jobs on a connection are submitted
with its key.

**Everything is keyed by connection id from the first release**: the settings,
the sealed destination (ADR 0004), the collector's loop and locks (ADR 0003),
and the return URL (ADR 0007). The connection id is a short slug chosen by the
admin, such as `default` or `gemeente-a`. It is not secret.

**The environment is part of every template selection.** The picker lists the
templates the environment serves, the data contract is read for the release it
serves, and the generation request carries the same `environmentKey`. A
connection without an environment uses Epistola's default resolution.

**The first release configures exactly one connection.** The settings screen
edits one; the storage holds a list of one. An admin screen for several
connections waits for a customer who needs it.

**Which user may use which templates** is decided in Nextcloud: an admin maps
Nextcloud groups to a connection, its catalogs and, optionally, an environment
that overrides the connection's default. A user whose groups reach two
connections or environments sees both in the template picker, labelled. The
first release has no mapping screen: every user sees every catalog of the one
connection, in its default environment.

**Requirements on each connection's Epistola application**, stated in the admin
guide and checked where the API allows:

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
  | `TEMPLATE_VIEW` | listing templates and environments, reading data contracts (ADR 0008) |

## Consequences

- Per-user Epistola accounts are not needed, and none are created.
- Epistola's own audit shows the application, not the person. Who generated
  what is visible in Nextcloud: the file's owner, its activity entry, and the
  tag (ADR 0009).
- The catalog and environment mapping is a convenience, not a security boundary:
  a key can reach every template and environment its application can.
- An environment that serves a draft renders that draft for every Nextcloud user
  mapped to it. Which environment production users get is the admin's choice,
  and the settings page shows what the environment serves.
- **The app adds no isolation between organisations sharing one Nextcloud.** If
  tenants are separate organisations, keeping their users and files apart is
  Nextcloud's own setup: groups, sharing rules, group folders. The admin guide
  says so.
- Per-tenant administration, such as a municipality managing its own connection,
  is not designed. Nextcloud delegates admin rights by settings section, not by
  group of users, so it needs a design of its own.
- Results that do not unseal (ADR 0004) are how a misconfigured application
  shows itself. The admin page counts them per connection.

## Amendment, 2026-12-16

First proposed as "one Epistola application per Nextcloud instance". Since an
application belongs to one tenant, that meant one tenant per instance. Amended to
one application per **connection**, with the first release configuring one, and
with the environment part of every template selection.
