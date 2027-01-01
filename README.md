# Epistola for Nextcloud

<img src="img/epistola-logo.svg" alt="" width="96" align="right">

A Nextcloud app that creates documents with [Epistola](https://github.com/epistola-app/epistola-suite)
from inside Nextcloud. Pick a template, let Nextcloud fill in what it knows (you,
your organisation, the contact the letter is for), complete the rest on
Epistola's form, and the PDF lands in your folder.

![Choosing a template in Nextcloud: catalogs on the left, templates as cards, and the chosen template with its recipient and folder in the sidebar](screenshots/1-choose-a-template.png)

| Complete it on Epistola's form | The PDF in your folder, tagged |
| --- | --- |
| ![Epistola's form, prefilled, with a preview of the letter](screenshots/2-complete-the-form.png) | ![The letter in the Files app, tagged epistola](screenshots/4-in-your-files.png) |

> **Status: 0.1.0-beta.1, the first beta.** It works end to end against Epistola
> Suite 2.2.2 on a local Nextcloud 35, and is tested against the Epistola
> contract's mock server. It has not yet run on a production Nextcloud. What is
> still open is in [`docs/open-questions.md`](docs/open-questions.md).

## What it does

- **Start a document** from the app, or from the **New** menu of the folder you
  are in. Templates come from every Epistola catalog the connection can see, as
  cards with their descriptions, with a search.
- **Prefill** from Nextcloud: your name and contact details, the contact you
  pick, your organisation and the date. Each template's data contract decides
  what it takes ([ADR 0008](docs/adr/0008-prefill-from-a-published-nextcloud-context.md)).
- **Complete** the document on Epistola's own form, with a preview
  ([ADR 0007](docs/adr/0007-complete-documents-on-epistolas-form.md)).
- **Receive** the PDF in the folder you chose, tagged `epistola` and
  `epistola:<catalog>/<template>` so retention rules can act on it
  ([ADR 0009](docs/adr/0009-tag-generated-documents.md)), with a notification.
  By default Epistola's copy is deleted once Nextcloud has it.
- **Generate without a form** from the command line (`occ epistola:generate`).
- **Connect** to more than one Epistola tenant, each optionally through an
  Epistola environment ([ADR 0005](docs/adr/0005-one-epistola-application-per-connection.md)).

Setting it up is in [`docs/admin.md`](docs/admin.md).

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
 │ Epistola app / Files "New" menu              │    │                      │
 │   "Document from template"                   │    │                      │
 │        │ gathers sender, recipient, …        │    │                      │
 │        ▼                                     │    │                      │
 │ epistola app ── generateDocument ───────────────▶ │ job, interactive     │
 │        │        (correlationId = sealed       │    │                      │
 │        │         user + folder)               │    │                      │
 │ browser ─────── Epistola's form ────────────────▶ │ person completes     │
 │        ◀─────── returnUrl ───────────────────────  │ renders the PDF      │
 │                                              │    │                      │
 │ return page, or a background job ───────────────▶ │ collect feed         │
 │        │ unseals the destination             │    │                      │
 │        ▼ writes the PDF, notifies the user   │    │                      │
 └──────────────────────────────────────────────┘    └──────────────────────┘
```

- **Submit:** the app sends the job with the destination sealed into its
  `correlationId` ([ADR 0004](docs/adr/0004-the-destination-travels-sealed-in-the-correlation-id.md)).
- **Complete:** the person finishes the document on Epistola's form
  ([ADR 0007](docs/adr/0007-complete-documents-on-epistolas-form.md)).
- **Collect:** the page someone waits on, or a background job, reads Epistola's
  result feed for everyone at once, so there is no job table and no polling per job
  ([ADR 0003](docs/adr/0003-an-active-collector-run-by-occ.md),
  [ADR 0012](docs/adr/0012-one-shared-check-delivers-for-everyone.md)).

See [`docs/architecture.md`](docs/architecture.md) for the flows in detail.

## Developing

PHP runs in a container (`bin/tool`), Node through [mise](https://mise.jdx.dev).
Start the Epistola Suite on port 4000 from its own checkout first (see
`local/setup.sh` for the command), then:

```bash
mise install            # Node, pnpm, gitleaks and reuse
mise run setup          # PHP and JavaScript dependencies, and the Git hooks
mise run test           # PHP unit tests
mise run lint           # formatting and static analysis
pnpm typecheck && pnpm build
local/setup.sh          # Nextcloud on http://localhost:8080, connected to the Suite
mise run screenshots    # the App Store screenshots, by going through the whole flow
mise run package        # the tarball a server installs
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

In production nothing has to run beside Nextcloud
([`docs/admin.md`](docs/admin.md)). The local setup keeps `occ epistola:collect`
listening in a container, which shows its output.

## Repository layout

    lib/                   the PHP app: Connection, Epistola (client), Destination
                           (sealing), Context (prefill), Template, Generation,
                           Collector, Storage, Notification, Controller, Command
    lib/Vendor/            Epistola's PHP client, fetched by scripts/contract_client.py
    src/                   the Vue pages: start, return, admin, and the Files menu entry
    tests/                 PHPUnit tests; fixtures captured from a running Suite
    local/                 the tools container and the local Nextcloud setup
    changelog/unreleased/  one file per notable change; see changelog/README.md
    scripts/               packaging, screenshots, info.xml validation, the changelog
    screenshots/           the App Store screenshots, taken by scripts/screenshots.mjs
    docs/admin.md          installing, configuring and running it, for administrators
    docs/releasing.md      how a release reaches the App Store
    docs/adr/              architecture decision records; read the index first
    docs/architecture.md   the flows: submit, complete, collect
    docs/features.md       what the app offers organisations, in phases
    docs/open-questions.md what must be proven before or while building
    docs/research/         what Nextcloud offers an app, with sources

[CONTRIBUTING.md](CONTRIBUTING.md) says how to propose a change, and
[SECURITY.md](SECURITY.md) how to report a vulnerability.

## Related repositories

| Repository | Relation |
| --- | --- |
| [epistola-suite](https://github.com/epistola-app/epistola-suite) | The Epistola server this app talks to |
| [epistola-contract](https://github.com/epistola-app/epistola-contract) | The API contract; the app's client follows it |
| [epistola-bridge](https://github.com/epistola-app/epistola-bridge) | Protocol bridges; its webhook relay is an alternative this app chose not to need |

## Licence

[EUPL-1.2](LICENSE) (ADR 0010).
