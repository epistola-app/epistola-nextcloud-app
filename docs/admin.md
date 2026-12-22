# Running Epistola for Nextcloud

For the administrator of a Nextcloud that will create documents from Epistola
templates. What the app does and why is in the [README](../README.md) and the
[architecture](architecture.md); this says what to set up.

## Requirements

- Nextcloud 35, with PHP 8.3 or later and the `sodium` extension (bundled with
  PHP since 7.2; Nextcloud itself needs it).
- An Epistola tenant, and an application in it for this Nextcloud.
- A shell on the Nextcloud server, to run the collector from cron.

## In Epistola

Create an application for this Nextcloud, used by nothing else: the app
collects every finished document of its application, and acknowledges results
it does not recognise so they do not come back (ADR 0003, ADR 0005).

Give its API key these permissions:

| Permission | For |
| --- | --- |
| `CATALOG_VIEW` | listing catalogs |
| `TEMPLATE_VIEW` | listing templates and environments, and reading data contracts for prefill |
| `DOCUMENT_GENERATE` | starting documents, collecting results, deleting delivered documents |
| `DOCUMENT_VIEW` | showing a job's progress, and downloading finished documents |

Allow this Nextcloud as a return URL of the application, such as
`https://cloud.example.org`. Epistola's form sends people back to
`/apps/epistola/return/…` under it, and refuses a return URL it does not allow.

## In Nextcloud

1. Install the app into `custom_apps/epistola` and enable it:

       php occ app:enable epistola

   Enabling it creates the key that seals where each document goes (ADR 0004).

2. Configure the connection under **Administration settings → Epistola**: the
   API URL (such as `https://epistola.example.org/api`), the tenant, the API
   key, and optionally an environment and the organisation's details. Saving
   asks for your password again. **Test connection** lists the catalogs and
   environments the key can see, or says what is wrong.

   Or from the command line, for provisioning; the key can come from the
   environment so it stays out of shell history:

       EPISTOLA_API_KEY=… php occ epistola:connection:set default \
         --label "Epistola" --url https://epistola.example.org/api --tenant acme \
         --environment production --organisation "Gemeente Voorbeeld"

3. Run the collector from the web server user's crontab. It delivers finished
   documents; without it, nothing arrives.

       */5 * * * * php /var/www/nextcloud/occ epistola:collect --max-runtime=280

   Each run listens for up to 280 seconds, so with a run every five minutes a
   collector is almost always there. Two runs on one server do not overlap; the
   second stands aside.

   Run it on **one server, with a hostname that does not change**, also when
   Nextcloud itself runs on several. Epistola can divide the work between
   collectors, but may skip a result when one of them stops or returns under
   another hostname
   ([epistola-suite#1610](https://github.com/epistola-app/epistola-suite/issues/1610)).
   In containers, set the hostname of the one that runs the collector.

The API key stays with the server it was entered for: when the URL moves to
another host, port or scheme, the key has to be entered again.

## When Epistola runs on the local network

Nextcloud refuses outgoing requests to local and private addresses unless
`allow_local_remote_servers` is set, and the app follows that rule. If the test
says Nextcloud does not connect to the local network, and Epistola is meant to
be reached there, set in `config.php`:

    'allow_local_remote_servers' => true,

## Checking on it

    php occ epistola:connection:list

shows each connection, whether its key is set, when the collector last reached
Epistola and its last error. The settings page shows the same.

| Symptom | Look at |
| --- | --- |
| Documents never arrive | Is the cron job running, as the web server's user? `epistola:connection:list` shows when the collector last reached Epistola. |
| "Epistola refused the document" when starting | Usually the return URL: allow this Nextcloud's address in Epistola. |
| The test says the key may not read catalogs | A permission is missing from the key's application. |
| A user is told their storage is full | A document needs room in the folder it goes to: at least 1 MB to start one, and its own size to be saved. One that did not fit stays in Epistola. |
| A user is told a document could not be created | Their notification carries a reference: the request id. Epistola has the reason. |

Logs name a document by Epistola's request id, never by user or folder: where a
document goes is personal data, and travels sealed (ADR 0004).

## What it stores

Nothing about jobs. The connection list and its sealing keys are app settings,
the API keys stored as sensitive values. Finished documents become ordinary
files, tagged `epistola` and `epistola:<catalog>/<template>`, so retention and
access rules can act on them (ADR 0009). By default a document is deleted from
Epistola once it is in Nextcloud.
