# Releasing

Releases are built, signed and published by CI (ADR 0011). A person decides
when, and publishes a GitHub release; nobody builds a release by hand.

## Once: a certificate, the App Store, and two secrets

The App Store and every Nextcloud that installs the app check its signatures
against a certificate Nextcloud issues for the app id `epistola`. Requesting it
is for a person to do: Nextcloud's certificate repository requires each request
to be signed off by its human author.

1. **Request the certificate.** On the App Store, sign in and open
   <https://apps.nextcloud.com/developer/apps/submit>. Enter the app id
   `epistola` and choose **Generate key and CSR**: the private key is created in
   your browser and downloaded as `epistola.key`, and the App Store opens the
   request on <https://github.com/nextcloud/app-certificate-requests> for you.
   Keep `epistola.key` secret, in a password manager: it signs every release,
   and losing it means a new certificate and losing every published release.

   Alternatively, create the key and request yourself and open that pull
   request with `git commit -s`:

       openssl req -nodes -newkey rsa:4096 -keyout epistola.key -out epistola.csr -subj "/CN=epistola"

2. **Register the app** once the request is merged and
   `epistola/epistola.crt` is in that repository:
   <https://apps.nextcloud.com/developer/apps/new?app_id=epistola> loads the
   certificate; **Generate signature from private key in browser** signs the app
   id with `epistola.key`.

3. **Create an App Store API token** under your account on apps.nextcloud.com.

4. **Store the secrets.** In this repository's settings, create the environment
   `appstore` and give it two secrets: `APP_PRIVATE_KEY`, the whole contents of
   `epistola.key`, and `APPSTORE_TOKEN`. Add yourself as a required reviewer if a
   release should wait for a second click.

The App Store's own instructions are the reference:
<https://nextcloudappstore.readthedocs.io/en/latest/developer.html>.

The certificate expires. The App Store then refuses new releases, so renew it
before it runs out by asking in the certificate repository; the private key stays
the same.

## Every release

1. Set the version in `appinfo/info.xml` and `package.json`; they must agree,
   and the package step fails when they do not.
2. If a new Nextcloud major is out, test against it and raise `max-version`.
3. Turn `## [Unreleased]` in `CHANGELOG.md` into the version and date.
4. Merge that, then publish a GitHub release whose tag is the version with a `v`
   in front: `v0.1.0`.

`.github/workflows/release.yml` then checks the tag against `info.xml`, builds
and signs the tarball, attaches it to the release as `epistola-0.1.0.tar.gz`, and
publishes it on the App Store.

## Trying a package

    mise run package

builds `build/artifacts/epistola.tar.gz`, unsigned, as a server installs it:
unpack it into `custom_apps/` and `occ app:enable epistola`. Nextcloud accepts an
unsigned app in `custom_apps`; only the App Store requires the signature.
