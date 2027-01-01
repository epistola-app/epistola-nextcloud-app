# Running Epistola for Nextcloud

For the administrator of a Nextcloud that will create documents from Epistola
templates. What the app does and why is in the [README](../README.md) and the
[architecture](architecture.md); this says what to set up.

## Requirements

- Nextcloud 35 on PHP 8.5, with the `sodium` extension (bundled with PHP; Nextcloud
  itself needs it). Nextcloud 35 also runs on PHP 8.3 and 8.4, but this app does not
  (ADR 0014), and Nextcloud 35 does not run on PHP 8.6.
- An Epistola tenant, and an application in it for this Nextcloud.
- Recommended: Nextcloud's background jobs set to Cron.

## In Epistola

Create an application for this Nextcloud, used by nothing else: the app
collects every finished document of its application, and acknowledges results
it does not recognise so they do not come back (ADR 0003, ADR 0005).

- **One Nextcloud on several servers** needs one application. Its servers divide
  the work among themselves (ADR 0013). They need different host names and the
  right time.
- **Several Nextclouds** need an application each, also within one tenant. Two that
  share one get each other's documents, and those are lost.
- **A copy of a Nextcloud**, such as a test server made from production, has the same
  key and collects production's documents into the copy. Before the copy goes
  online, give it a key of another application, or keep it from reaching Epistola.

Give its API key these permissions:

| Permission | For |
| --- | --- |
| `CATALOG_VIEW` | listing catalogs |
| `TEMPLATE_VIEW` | listing templates and environments, and reading data contracts for prefill |
| `DOCUMENT_GENERATE` | starting documents, collecting results, deleting delivered documents |
| `DOCUMENT_VIEW` | downloading finished documents, and asking about a form that was left |

Allow this Nextcloud as a return URL of the application, such as
`https://cloud.example.org`. Epistola's form sends people back to
`/apps/epistola/return/…` under it, and refuses a return URL it does not allow.

### The form inside Nextcloud

People complete a document on Epistola's form. Two settings decide where it opens:

| In Nextcloud: **Where people complete a document** | In Epistola: **Form embedding addresses** of the application | The form opens |
| --- | --- | --- |
| Inside Nextcloud (default) | has this Nextcloud, such as `https://cloud.example.org` | inside Nextcloud |
| Inside Nextcloud (default) | does not have it | on a page of Epistola |
| On a page of Epistola | either | on a page of Epistola |

A change works from the next document on. From the command line it is
`occ epistola:connection:set --form nextcloud` or `--form epistola`.

- Epistola Suite 2.2.2 cannot do this yet; it needs a later release.
- Nextcloud and Epistola's public address must both be on https.
- **Test connection** says whether it works, and which address to add.
- When Nextcloud is on the internet and Epistola only on your own network, Chrome and
  Edge ask each person for permission first. The browser policy
  `LocalNetworkAccessAllowedForUrls` gives it beforehand.

## In Nextcloud

1. Install the app from the App Store. A beta is only on the Apps page of a
   Nextcloud on the beta, daily or git update channel. On the stable channel,
   install it from the command line, without changing the channel:

       php occ app:install --allow-unstable epistola

   and update it with `php occ app:update --allow-unstable epistola`. Without
   access to the App Store, unpack the tarball of a
   [release](https://github.com/epistola-app/epistola-nextcloud-app/releases)
   into `custom_apps/` and run `php occ app:enable epistola`.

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

That is all.

### How documents arrive

Whoever stays on the page after the form gets the document within seconds: that
page has Nextcloud collect what is finished, for everyone who is waiting. For
whoever closed it, Nextcloud's background jobs do the same, normally every five
minutes. That is why Nextcloud's recommended setting matters: **Administration
settings → Basic settings → Background jobs → Cron**.

However many people wait, each server asks Epistola what is finished with one
request at a time, at most every two seconds, and collects for a server that has
gone quiet as well (ADR 0012, ADR 0013). No service, crontab line or shared cache has to be added.

`php occ epistola:collect` delivers what is waiting at once, for trying things
out. With `--max-runtime=<seconds>` it goes on listening.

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
| Documents never arrive | `epistola:connection:list` shows when the app last reached Epistola, and its last error. |
| Documents arrive only while someone waits | Do Nextcloud's background jobs run from cron? Administration settings → Basic settings shows when they last ran. |
| "Epistola refused the document" when starting | Usually the return URL: allow this Nextcloud's address in Epistola. |
| The form opens on a page of Epistola, not inside Nextcloud | **Test connection** says what is missing ([above](#the-form-inside-nextcloud)). |
| "The form does not open here yet" | This browser cannot reach Epistola, was not given permission to, or a proxy adds a content security policy of its own. The form still opens as a page. |
| The test says the key may not read catalogs | A permission is missing from the key's application. |
| A user is told their storage is full | A document needs room in the folder it goes to: at least 1 MB to start one, and its own size to be saved. One that did not fit stays in Epistola. |
| A user is told a document could not be created | Their notification carries a reference: the request id. Epistola has the reason. |

Logs name a document by Epistola's request id, never by user or folder: where a
document goes is personal data, and travels sealed (ADR 0004).

## What it stores

Nothing about jobs. One small table holds, for each connection, until when a
delivery is running, so that there is one at a time. The connection list and its sealing keys are app settings,
the API keys stored as sensitive values. Finished documents become ordinary
files, tagged `epistola` and `epistola:<catalog>/<template>`, so retention and
access rules can act on them (ADR 0009). By default a document is deleted from
Epistola once it is in Nextcloud.
