# Security policy

## Reporting a vulnerability

Report it privately through GitHub's
[private vulnerability reporting](https://github.com/epistola-app/epistola-nextcloud-app/security/advisories/new).
Do not open a public issue or pull request, and do not push a proof of concept
to a public fork: either discloses the vulnerability before there is a fix.

Say which versions of the app, Nextcloud and the Epistola Suite are affected,
how to reproduce it, and what an attacker gains. A vulnerability in Nextcloud
itself goes to [Nextcloud](https://nextcloud.com/security/), and one in the
Suite to [epistola-suite](https://github.com/epistola-app/epistola-suite/security/policy).

## Supported versions

Security fixes go into the newest release.

## What is checked automatically

- **Every pull request**: the whole history for committed secrets (gitleaks),
  the front end and the workflows (CodeQL), and the PHP code (Psalm).
- **Every day**: the dependencies, against newly published vulnerabilities
  (`security-scan.yml`).
- **Renovate** proposes updates, and does not hold back a fix for a known
  vulnerability for the week other updates wait.
