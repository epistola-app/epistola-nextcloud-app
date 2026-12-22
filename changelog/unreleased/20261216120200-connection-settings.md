---
type: feat
scopes: [admin]
title: Administrators connect Nextcloud to an Epistola application.
---

The settings page holds the connection, tests it, and shows how the collector is doing. `occ epistola:connection:set` and `occ epistola:connection:list` do the same from the command line. Connections are a list keyed by id; this release configures one. The administrator's guide, `docs/admin.md`, covers the permissions, the return URL, the cron job, and what to check when documents do not arrive.
