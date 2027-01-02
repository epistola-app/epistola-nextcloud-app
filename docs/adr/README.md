# Architecture decision records

Every material product, architecture, security, reliability and delivery
decision for Epistola for Nextcloud is recorded here. ADRs use `Proposed`,
`Accepted`, `Superseded` or `Rejected` status and are never silently rewritten
after acceptance: amend or supersede them, and update this table.

`Proposed` is a legitimate status for a design not yet built. `Accepted` here
means the decision was taken, not that it has been built.

| ADR | Title | Status |
| --- | --- | --- |
| 0001 | [A Nextcloud app of its own, not a Bridge](0001-a-nextcloud-app-of-its-own.md) | Accepted |
| 0002 | [A classic PHP app, not an External App](0002-a-classic-php-app-not-an-external-app.md) | Accepted |
| 0003 | [An active collector, run by occ](0003-an-active-collector-run-by-occ.md) | Accepted, amended 2026-12-29 |
| 0004 | [The destination travels sealed in the correlation id](0004-the-destination-travels-sealed-in-the-correlation-id.md) | Accepted, amended 2026-12-16 |
| 0005 | [One Epistola application per connection](0005-one-epistola-application-per-connection.md) | Accepted, amended 2026-12-16 |
| 0006 | [A small PHP client inside the app](0006-a-small-php-client-inside-the-app.md) | Superseded by 0014 |
| 0007 | [Complete documents on Epistola's form](0007-complete-documents-on-epistolas-form.md) | Accepted, amended 2027-01-02 |
| 0008 | [Prefill from a published Nextcloud context](0008-prefill-from-a-published-nextcloud-context.md) | Accepted, amended 2026-12-16 |
| 0009 | [Tag generated documents](0009-tag-generated-documents.md) | Accepted |
| 0010 | [Licence: EUPL-1.2](0010-licence.md) | Accepted |
| 0011 | [Distribution through the App Store, built and signed by CI](0011-distribution-through-the-app-store.md) | Accepted |
| 0012 | [One shared check delivers for everyone](0012-one-shared-check-delivers-for-everyone.md) | Accepted, amended 2026-12-30 |
| 0013 | [Each server is a node of Epistola](0013-each-server-is-a-node-of-epistola.md) | Accepted |
| 0014 | [The contract's PHP client, in a namespace of our own](0014-the-contracts-php-client.md) | Accepted |

## Format

    # N. Title

    Date: YYYY-MM-DD

    - Status: Proposed
    - Related: other ADRs, and ADRs of the Bridge, contract or Suite by name

    ## Context
    ## Decision
    ## Consequences
