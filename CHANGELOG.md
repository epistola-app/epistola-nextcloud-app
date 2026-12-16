# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- The design of the app, before any code: architecture decision records
  0001–0011, the architecture, the feature plan, the open questions, and the
  research into what Nextcloud offers an app.
- A first working app for Nextcloud 35. A person starts a document from an
  Epistola template, from the app or from the Files app's New menu. They choose
  a recipient from their contacts and a folder, then complete Epistola's form,
  which is prefilled from their profile and the contact. The PDF arrives in the
  folder, tagged `epistola` and `epistola:<catalog>/<template>`, with a
  notification.
- `occ epistola:collect`, the collector: run from cron, it delivers results from
  every connection's collect feed. It acknowledges only what it has handled, and
  gives up a result that fails five runs in a row, so that result does not block
  the rest.
- `occ epistola:generate`, to start a document without the form.
- `occ epistola:connection:set` and `occ epistola:connection:list`.
- Admin settings for the connection, with a connection test and the collector's
  status.
- Connections are a list keyed by id. The first release configures one.
- A local development setup: Nextcloud with PostgreSQL and a collector, connected
  to a running Epistola Suite.
- Tests of the Epistola client against the contract's mock server
  (`mise run test:contract`): every request the app sends is one the contract
  accepts.
- An administrator's guide, `docs/admin.md`: the Epistola permissions and
  return URL, the connection, the cron job, and what to check when documents do
  not arrive.
- Releases through the Nextcloud App Store, built and signed by CI (ADR 0011).
  Publishing a GitHub release `vX.Y.Z` builds the tarball with
  `scripts/package.sh`, signs it, attaches it to the release and pushes it to the
  App Store. `mise run package` builds the same tarball locally; CI builds it on
  every pull request and validates `appinfo/info.xml` against the App Store's
  schema. `docs/releasing.md` describes the one-time setup.
- Licensed under the EUPL-1.2 (ADR 0010), with every file covered through
  `REUSE.toml`.

### Changed

- The start page is laid out as a Nextcloud app: the catalogs in the
  navigation with how many templates each holds, the templates as cards with
  their descriptions and a search, and the chosen template in a sidebar with
  the recipient, the folder and what Nextcloud fills in.
- `mise run screenshots` takes the App Store screenshots from the running app,
  going through the whole flow: choosing a template, Epistola's form, the
  delivered letter, and the Files menu. `info.xml` lists them.
- The README shows the app, says what it does, and no longer calls it a design.
- The app carries the Epistola logo: in full colour on the start page, and in
  one colour as the app icon and in the Files app's New menu.

### Security

- Saving a connection asks for the administrator's password again: its API key
  lets whoever holds it generate documents in the organisation's name.
- The app follows Nextcloud's rule on local addresses instead of overriding it.
  An Epistola on the local network needs `allow_local_remote_servers`, and the
  connection test says so.
