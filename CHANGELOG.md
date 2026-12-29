# Changelog

All notable changes to Epistola for Nextcloud, newest release first. This project
uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

What is not released yet is under
[`changelog/unreleased/`](https://github.com/epistola-app/epistola-nextcloud-app/tree/main/changelog/unreleased),
one file per change.

## [0.1.0-beta.1] - 2026-12-29

The first beta of Epistola for Nextcloud: start a document from an Epistola template in the folder you are working in, and receive the PDF there. It needs Nextcloud 35 with its background jobs set to Cron, and an Epistola Suite 2.2 or later. It is meant for small tests, on a test server: every open waiting page asks Epistola for its document's status every few seconds, which is too much when many people create documents at once.

- feat(admin): **Administrators connect Nextcloud to an Epistola application.** The settings page holds the connection, tests it, and shows how the collector is doing. `occ epistola:connection:set` and `occ epistola:connection:list` do the same from the command line. Connections are a list keyed by id; this release configures one. The administrator's guide, `docs/admin.md`, covers the permissions, the return URL, how soon documents arrive, and what to check when documents do not arrive.

- feat(collector): **Finished documents are delivered by Nextcloud's own background jobs.** There is no cron job to add. Every run of Nextcloud's cron delivers what is waiting, and goes on listening while people are creating documents. `occ epistola:collect`, run from cron as well, delivers every document within seconds. The app acknowledges only what it has handled, and gives up a result that fails five runs in a row, so that result does not block the rest.

- **[user]** feat(documents): **Create documents from Epistola templates in Nextcloud 35.** Start from the app, which shows each catalog's templates as searchable cards, or from the New menu of the folder you are in. Choose a recipient from your contacts and a folder, and complete Epistola's form, prefilled from your profile, the contact and your organisation. The PDF arrives in the folder with a notification, tagged `epistola` and `epistola:<catalog>/<template>`.

- feat(documents): **Start a document without the form.** `occ epistola:generate` submits a document for a user from the command line, for automation and for trying a connection.

- **[user]** feat(documents): **You are told when your storage is too full for a document.** A document does not start when the chosen folder has less than 1 MB left. One that turns out not to fit when it is finished is announced as such, and stays in Epistola. Documents of other people are not held up.

- feat(security): **Saving a connection asks for the administrator's password again.** The connection's API key lets whoever holds it generate documents in the organisation's name.

- feat(security): **The app follows Nextcloud's rule on local addresses.** An Epistola on the local network needs `allow_local_remote_servers`, and the connection test says so.

- **[dev]** docs(development): **The design, a local setup and contract tests come with the app.** The architecture decision records, the open questions and the research into Nextcloud are under `docs/`. `local/setup.sh` starts Nextcloud with a collector against a running Epistola Suite, and `mise run test:contract` tests the Epistola client against the contract's mock server.

- docs(licence): **The app is licensed under the EUPL-1.2.** Every file is covered through `REUSE.toml` (ADR 0010).

- **[dev]** build(release): **Releases are built, signed and published to the App Store by CI.** Publishing a GitHub release builds the same tarball as `mise run package`, signs it, attaches it to the release and pushes it to the App Store (ADR 0011, `docs/releasing.md`). `mise run screenshots` takes the App Store screenshots by going through the whole flow.

- **[dev]** chore(repository): **The repository is maintained the way epistola-suite is.** Renovate proposes dependency updates, CodeQL and gitleaks scan the code and its history, a daily audit reports vulnerable dependencies, Git hooks check commit messages and staged secrets, and changelog entries are fragments under `changelog/unreleased/`.
