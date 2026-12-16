# 2. A classic PHP app, not an External App

Date: 2026-12-16

- Status: Accepted
- Related: 0001, 0003; [research](../research/nextcloud-integration-points.md)

## Context

Nextcloud offers two kinds of app.

**A classic app** is PHP with a JavaScript front end, loaded into Nextcloud's own
process. It uses Nextcloud's public PHP interfaces (`OCP\…`) directly.

**An External App (ExApp)** is a service in any language that Nextcloud installs
and proxies to through the AppAPI app. Nextcloud and the ExApp authenticate each
other with a shared secret in the `AUTHORIZATION-APP-API` header, and the ExApp
can act as any user. This would have let the app be written in Kotlin, like the
rest of Epistola.

What decides between them is what the features need (see
[`docs/features.md`](../features.md)):

| Extension point | Classic app | ExApp |
| --- | --- | --- |
| Files "New" menu, template creators with fields (`ITemplateManager`) | yes | no |
| A dialog or sidebar tab inside Files (`@nextcloud/files`) | yes | no; it can only navigate to its own page |
| Contacts menu action ("Write letter…") | yes | no |
| Flow operations ("when a file lands in X, generate") | yes | no |
| Unified Search provider, which also becomes an AI agent tool | yes | no |
| File action (right-click) | yes | yes, as a redirect to its own page |
| Top-menu page, settings, notifications, occ commands | yes | yes |
| TaskProcessing provider and custom task type | yes | yes |
| Contacts, calendar, user profile, files | in-process PHP calls | DAV or OCS calls back into Nextcloud as the user; only partly documented |

ExApps also have a deployment cost:

- AppAPI needs a deploy daemon, and since Nextcloud 32 that is **HaRP**. The
  Docker Socket Proxy is deprecated, and Nextcloud 36's admin manual says it is
  no longer managed. An admin has to set HaRP up first.
- An ExApp image must carry HaRP's `frpc` client and its `start.sh` entrypoint.
- An ExApp gets environment variables and one volume. It gets no database.

A hybrid was considered: a thin PHP app for the extension points, calling a
Kotlin ExApp for the work. It has both costs and still needs the PHP app.

## Decision

**A classic Nextcloud app, in PHP and Vue.** App id `epistola`.

## Consequences

- Every extension point in the table is available, and Nextcloud data is read
  through in-process calls rather than through HTTP back into Nextcloud.
- It installs from the App Store on any Nextcloud, hosted ones included, with no
  deploy daemon. A hosted instance may still lack shell access for the
  collector's cron line (ADR 0003).
- Epistola gains a PHP and Vue code base to maintain, outside its Kotlin stack.
- The app shares Nextcloud's PHP process and autoloader. Its dependencies must
  not clash with the server's own: it uses Nextcloud's HTTP client rather than
  bundling another Guzzle (ADR 0006).
- App Store rules apply: an AGPL-compatible licence (ADR 0010), signed release
  archives, and support for the current Nextcloud release plus one.
