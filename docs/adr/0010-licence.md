# 10. Licence

Date: 2026-12-16

- Status: Accepted
- Related: 0002, 0011

## Context

The app runs inside Nextcloud, which is AGPL-3.0, and is to be published on the
Nextcloud App Store (ADR 0011). Epistola Suite is AGPL-3.0-only. The Epistola
contract, whose specification this app's client follows, is EUPL-1.2.

This ADR first proposed AGPL-3.0-or-later, reasoning that the App Store asks for
the AGPL or a licence compatible with it. That rule does not force the AGPL
itself: the App Store's schema for `appinfo/info.xml`
(apps.nextcloud.com/schema/apps/info.xsd, read 2026-12-16) lists the SPDX
identifiers it accepts, `EUPL-1.2` among them, and the EUPL's compatibility
clause names the AGPL v3. So the App Store does not decide the question.

## Decision

**EUPL-1.2**, the licence of the Epistola contract.

The licence text is `LICENSES/EUPL-1.2.txt`, the SPDX canonical text, with a
copy in `LICENSE` where GitHub and the App Store look for it. Every file is
covered through `REUSE.toml`, as in the contract repository, and `reuse lint`
checks it.

## Consequences

- `appinfo/info.xml` declares `<licence>EUPL-1.2</licence>`, which the App Store
  accepts.
- The EUPL's compatibility clause lists the GNU AGPL v3, so the app and the
  Nextcloud it runs in can be distributed together under the AGPL where that is
  required.
- Code may be taken from the contract (EUPL-1.2) without relicensing. Code from
  Epistola Suite (AGPL-3.0-only) may not be copied into this app.
