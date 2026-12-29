# Releasing

Releases are built, signed and published by CI (ADR 0011). A person decides
when, and publishes a GitHub release; nobody builds a release by hand.

## Where the secrets live

Every secret a release needs is kept in the 1Password account of Epistola
Nederland B.V., in the **Operations** vault. Nothing else is the master copy: the
GitHub secrets are set from these items, and no copy of the private key stays on
anyone's disk. The commands below expect that account's sign-in address in
`OP_ACCOUNT`, which `op` reads by itself.

| 1Password item (vault Operations) | What it is | Used for |
| --- | --- | --- |
| `Epistola Nextcloud app: signing key` (document) | `epistola.key`, the RSA 4096 private key of the app's certificate | signing every release, registering the app, the `APP_PRIVATE_KEY` secret |
| `Epistola Nextcloud app: CSR` (document) | `epistola.csr`, the certificate signing request, `CN=epistola` | requesting and renewing the certificate |
| `nextcloud epistola` (login) | the apps.nextcloud.com account that owns the app | the App Store's developer pages, creating the API token |
| `Epistola Nextcloud app: App Store token` (API credential) | the token the release workflow publishes with | the `APPSTORE_TOKEN` secret |

The certificate itself, `epistola.crt`, is public: Nextcloud publishes it at
<https://github.com/nextcloud/app-certificate-requests/tree/master/epistola>,
and the release workflow fetches it from there.

Losing the signing key means a new certificate, and registering the app again
deletes every release already on the App Store. If it leaks, request a new
certificate at once: Nextcloud revokes the old one.

## Once: a certificate, the App Store, and two secrets

The App Store and every Nextcloud that installs the app check its signatures
against a certificate Nextcloud issues for the app id `epistola`. Requesting it
is for a person to do: Nextcloud's certificate repository requires each request
to be signed off by its human author.

1. **Create the key and the request**, straight into 1Password. Done on
   2026-12-16; repeat only to replace a lost or leaked key:

       d=$(mktemp -d) && openssl req -nodes -newkey rsa:4096 -keyout "$d/epistola.key" \
         -out "$d/epistola.csr" -subj "/CN=epistola" 2>/dev/null \
         && op document create "$d/epistola.key" --title "Epistola Nextcloud app: signing key" --vault Operations \
         && op document create "$d/epistola.csr" --title "Epistola Nextcloud app: CSR" --vault Operations \
         && cat "$d/epistola.csr" && rm "$d/epistola.key"

2. **Request the certificate.** Sign in to the App Store, open
   <https://apps.nextcloud.com/developer/apps/submit>, enter the app id
   `epistola` and paste the CSR. The App Store opens the request on
   <https://github.com/nextcloud/app-certificate-requests> for you; follow it
   there, and sign off any commit it asks for yourself.

3. **Register the app** once the request is merged and
   `epistola/epistola.crt` is in that repository:
   <https://apps.nextcloud.com/developer/apps/new?app_id=epistola> loads the
   certificate and asks for a signature over the app id. Make it with the key
   from 1Password, without writing the key to disk:

       echo -n "epistola" | openssl dgst -sha512 \
         -sign <(op document get "Epistola Nextcloud app: signing key" --vault Operations) | openssl base64 | pbcopy

   Leave the enterprise-only option off: it hides the app from every Nextcloud
   without a subscription, and cannot be changed after registration. Done on
   2026-12-29.

4. **Create an App Store API token** under the account on apps.nextcloud.com,
   and store it in the Operations vault.

5. **Set the secrets** in this repository's environment `appstore`, from
   1Password, so neither value is typed or shown. Done on 2026-12-29; repeat it
   when the key or the token changes:

       gh api -X PUT repos/epistola-app/epistola-nextcloud-app/environments/appstore
       op document get "Epistola Nextcloud app: signing key" --vault Operations \
         | gh secret set APP_PRIVATE_KEY --env appstore -R epistola-app/epistola-nextcloud-app
       op read "op://Operations/edlrtc4xibxsnjat4m6vqlne7e/credential" \
         | gh secret set APPSTORE_TOKEN --env appstore -R epistola-app/epistola-nextcloud-app

   The token is read by its item's id, because `op read` accepts no colon in a
   name.

   Add a required reviewer to the environment if a release should wait for a
   second click.

The App Store's own instructions are the reference:
<https://nextcloudappstore.readthedocs.io/en/latest/developer.html>.

The certificate expires. The App Store then refuses new releases, so renew it
before it runs out by asking in the certificate repository, with the CSR from
1Password; the private key stays the same. After a renewal, register the app
again (step 3).

## Every release

1. Set the version in `appinfo/info.xml` and `package.json`; they must agree,
   and the package step fails when they do not.
2. If a new Nextcloud major is out, test against it and raise `max-version`.
3. Take new screenshots with `mise run screenshots`, against the local setup and
   a Suite with the demo data, and commit `screenshots/`. The run goes through
   the whole flow, so it fails if any step of it is broken. `info.xml` points the
   App Store at these files on `main`.
4. Run `scripts/changelog.py release 0.1.0`: it moves the fragments under
   `changelog/unreleased/` into a dated section of `CHANGELOG.md`. Replace the
   placeholder with a summary of one to three sentences; the release workflow
   refuses a version without one. Update `softwareVersion` and `releaseDate` in
   `publiccode.yml`.
5. Merge that, then publish a GitHub release whose tag is the version with a `v`
   in front: `v0.1.0`.

`.github/workflows/release.yml` then checks the tag against `info.xml`, builds
and signs the tarball, attaches it to the release as `epistola-0.1.0.tar.gz`, and
publishes it on the App Store.

### A beta

A version with a suffix, such as `0.1.0-beta.1` with tag `v0.1.0-beta.1`, is a
pre-release to the App Store: only a Nextcloud on the beta, daily or git
update channel is offered it. Without the suffix, every Nextcloud 35 is. The App
Store takes a pre-release's notes from an `[Unreleased]` section, so
`scripts/package.sh` gives its section that heading in the tarball.

## Trying a package

    mise run package

builds `build/artifacts/epistola.tar.gz`, unsigned, as a server installs it:
unpack it into `custom_apps/` and `occ app:enable epistola`. Nextcloud accepts an
unsigned app in `custom_apps`; only the App Store requires the signature.
