---
type: build
scopes: [release]
audience: dev
title: Releases are built, signed and published to the App Store by CI.
---

Publishing a GitHub release builds the same tarball as `mise run package`, signs it, attaches it to the release and pushes it to the App Store (ADR 0011, `docs/releasing.md`). `mise run screenshots` takes the App Store screenshots by going through the whole flow.
