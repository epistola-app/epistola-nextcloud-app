# 11. Distribution through the App Store, built and signed by CI

Date: 2026-12-16

- Status: Accepted
- Related: 0002, 0010

## Context

A Nextcloud app reaches its users in one of three ways: from the Nextcloud App
Store, which every Nextcloud can install from and update through; as a tarball an
administrator unpacks into `custom_apps`; or built into an organisation's own
Nextcloud image. Only the first gives updates without the administrator doing
anything but clicking.

The App Store takes a release as a URL to a tarball and a signature over it,
made with the private key of a certificate Nextcloud issues for the app id. The
tarball itself carries a second signature, `appinfo/signature.json`, made with
`occ integrity:sign-app`, which Nextcloud checks when it installs or updates the
app. Nextcloud's own apps release through a shared workflow
(nextcloud/.github, `appstore-build-publish.yml`) that does both.

## Decision

**The app is published on the App Store, by CI, from a published GitHub release.**
No person builds or signs a release on their own machine.

- `scripts/package.sh` builds the tarball: the front end, then only what a
  Nextcloud server needs (`appinfo`, `lib`, `templates`, `img`, `js`, the licence
  and the changelog). The same script runs locally (`mise run package`), on every
  pull request, and at release, so the release build is the one CI has tested.
- CI validates `appinfo/info.xml` against the App Store's schema on every pull
  request, and checks that `info.xml` and `package.json` carry the same version.
- Publishing a GitHub release `vX.Y.Z` runs `.github/workflows/release.yml`. It
  checks the tag against `info.xml`, packages, signs with `occ
  integrity:sign-app` against the Nextcloud release named as the minimum
  version, attaches the tarball to the release, and pushes it to the App Store
  with Nextcloud's push action. It follows Nextcloud's shared workflow, with
  this repository's own packaging and tooling.
- The private key and the App Store token are repository secrets. The
  certificate is fetched from nextcloud/app-certificate-requests, where
  Nextcloud publishes it.

## Consequences

- A release needs three things done once, by a person: a certificate requested
  from Nextcloud for the app id `epistola`, the app registered on the App Store
  with it, and the secrets `APP_PRIVATE_KEY` and `APPSTORE_TOKEN` set. See
  `docs/releasing.md`.
- `max-version` in `info.xml` limits which Nextcloud versions may install a
  release. A new Nextcloud major needs at least a release that allows it.
- The tarball attached to each GitHub release is also how an administrator who
  does not use the App Store installs the app.
