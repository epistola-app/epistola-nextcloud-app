---
type: feat
scopes: [epistola]
breaking: true
maturity: beta
issues: [2]
title: The app talks to Epistola through Epistola's own PHP client, and needs PHP 8.5.
---

Nextcloud 35 also runs on PHP 8.3 and 8.4, but this app no longer does. The client comes from the same
source as Epistola's API and is tested with its other clients, so the app keeps up with Epistola more
easily. An API URL that redirects to another address is now refused: enter the address it redirects to.
