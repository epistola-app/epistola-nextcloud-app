# Epistola for Nextcloud

A Nextcloud app that creates documents with [Epistola](https://github.com/epistola-app/epistola-suite)
from inside Nextcloud. Pick a template, let Nextcloud fill in what it knows (you,
the recipient, the appointment), complete the rest on Epistola's form, and the
PDF lands in your folder.

> **Design stage.** Nothing here runs yet. This repository holds the design:
> the decisions in [`docs/adr/`](docs/adr/README.md), the feature plan in
> [`docs/features.md`](docs/features.md), and what still has to be proven in
> [`docs/open-questions.md`](docs/open-questions.md).

## What it is, and what it is not

It is a **classic Nextcloud app** (PHP and Vue), installed from the App Store
like any other ([ADR 0002](docs/adr/0002-a-classic-php-app-not-an-external-app.md)).
It needs no extra container and no AppAPI deploy daemon.

It is **not a Bridge.** The [Epistola Bridge](https://github.com/epistola-app/epistola-bridge)
speaks protocols that other systems already use, such as StUF-DCR and
SmartDocuments. Nextcloud has no document protocol to imitate, so Epistola joins
it as an app instead ([ADR 0001](docs/adr/0001-a-nextcloud-app-of-its-own.md)).

## How it works

```
 Nextcloud                                           Epistola
 ┌──────────────────────────────────────────────┐    ┌──────────────────────┐
 │ Files / Contacts / Tables UI                 │    │                      │
 │   "New document from template"               │    │                      │
 │        │ gathers sender, recipient, …        │    │                      │
 │        ▼                                     │    │                      │
 │ epistola app ── generateDocument ───────────────▶ │ job, interactive     │
 │        │        (correlationId = sealed       │    │                      │
 │        │         user + folder)               │    │                      │
 │ browser ─────── Epistola's form ────────────────▶ │ person completes     │
 │        ◀─────── returnUrl ───────────────────────  │ renders the PDF      │
 │                                              │    │                      │
 │ occ epistola:collect (cron, every minute) ──────▶ │ collect feed         │
 │        │ unseals the destination             │    │                      │
 │        ▼ writes the PDF, notifies the user   │    │                      │
 └──────────────────────────────────────────────┘    └──────────────────────┘
```

- **Submit:** the app sends the job with the destination sealed into its
  `correlationId` ([ADR 0004](docs/adr/0004-the-destination-travels-sealed-in-the-correlation-id.md)).
- **Complete:** the person finishes the document on Epistola's form
  ([ADR 0007](docs/adr/0007-complete-documents-on-epistolas-form.md)).
- **Collect:** an occ command drains Epistola's result feed, so no job table and
  no per-job polling are needed ([ADR 0003](docs/adr/0003-an-active-collector-run-by-occ.md)).

See [`docs/architecture.md`](docs/architecture.md) for the flows in detail.

## Developing

PHP runs in a container (`bin/tool`), Node through [mise](https://mise.jdx.dev).
Start the Epistola Suite on port 4000 from its own checkout first (see
`local/setup.sh` for the command), then:

```bash
mise install            # Node and pnpm
mise run setup          # PHP and JavaScript dependencies
mise run test           # PHP unit tests
mise run lint           # formatting and static analysis
pnpm typecheck && pnpm build
local/setup.sh          # Nextcloud on http://localhost:8080, connected to the Suite
```

`local/setup.sh` starts Nextcloud 35 with PostgreSQL and a collector beside it,
enables the app, configures the `default` connection for the Suite's demo
tenant, creates `alice` (password `alice-password`) with a profile and a
`Brieven` folder, and allows `http://localhost:8080` as a return URL of the
demo application in the Suite's database.

To try it unattended, without the form:

```bash
docker compose exec -u www-data nextcloud php occ epistola:generate alice \
  exchange.epistola.app/epistola/epistola-demo/simple-letter /Brieven \
  --data '{"subject":"Test","body":"Hello","sender":{"name":"Alice","address":"Plein 1","city":"Utrecht"},"recipient":{"name":"Bob","address":"Straat 1","city":"Utrecht"}}'
```

Nextcloud logs `dns_get_record(): A temporary server error occurred` for
`host.containers.internal`, which only the hosts file knows. It is harmless.

In production the collector runs from the web server user's crontab (see
[`docs/admin.md`](docs/admin.md) for the rest of the setup):

    */5 * * * * php /var/www/nextcloud/occ epistola:collect --max-runtime=280

## Repository layout

    lib/                   the PHP app: Connection, Epistola (client), Destination
                           (sealing), Context (prefill), Template, Generation,
                           Collector, Storage, Notification, Controller, Command
    src/                   the Vue pages: start, return, admin, and the Files menu entry
    tests/                 PHPUnit tests; fixtures captured from a running Suite
    local/                 the tools container and the local Nextcloud setup
    scripts/               packaging, info.xml validation, the changelog check
    docs/admin.md          installing, configuring and running it, for administrators
    docs/releasing.md      how a release reaches the App Store
    docs/adr/              architecture decision records; read the index first
    docs/architecture.md   the flows: submit, complete, collect
    docs/features.md       what the app offers organisations, in phases
    docs/open-questions.md what must be proven before or while building
    docs/research/         what Nextcloud offers an app, with sources

## Related repositories

| Repository | Relation |
| --- | --- |
| [epistola-suite](https://github.com/epistola-app/epistola-suite) | The Epistola server this app talks to |
| [epistola-contract](https://github.com/epistola-app/epistola-contract) | The API contract; the app's client follows it |
| [epistola-bridge](https://github.com/epistola-app/epistola-bridge) | Protocol bridges; its webhook relay is an alternative this app chose not to need |

## Licence

[EUPL-1.2](LICENSE) (ADR 0010).
