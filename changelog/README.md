# Changelog fragments

Every notable change adds **one small file** under `changelog/unreleased/` instead of editing
`CHANGELOG.md`. At release the fragments become one dated section and are removed. The format is
[epistola-suite's](https://github.com/epistola-app/epistola-suite/blob/main/changelog/README.md), so
an entry reads the same in both.

## What earns an entry

An entry is written for someone upgrading from the last release.

- **If it never shipped, it is not a change.** A bug introduced and fixed before a release has
  nothing to tell that reader.
- **One change to a reader is one entry**, however many pull requests it took.
- **Routine churn collapses** into a single `dev` entry, or none.

## Adding one

Create `changelog/unreleased/$(date -u +%Y%m%d%H%M%S)-<slug>.md`:

```markdown
---
type: feat
scopes: [collector]
audience: user
issues: [12]
title: Documents arrive without a cron job.
---

One paragraph: what changed and why it matters, not how it was built.
```

| Field      | Required | Meaning                                                                          |
| ---------- | -------- | -------------------------------------------------------------------------------- |
| `type`     | yes      | One of `feat`, `fix`, `perf`, `refactor`, `docs`, `test`, `build`, `ci`, `chore` |
| `scopes`   | yes      | One or more lowercase kebab-case areas, such as `[files]` or `[admin, security]` |
| `title`    | yes      | One sentence, ending in a full stop. It becomes the bold lead-in                 |
| `audience` | no       | `user` or `dev`. Omit when the change matters to everyone                        |
| `breaking` | no       | `true` for a breaking change                                                     |
| `maturity` | no       | `alpha` or `beta`, when a breaking change is to a surface that is not stable yet |
| `issues`   | no       | Issue numbers, such as `[12]`                                                    |

## What enforces this

- CI validates every fragment, and fails a pull request that changes what the app ships without
  adding one. Label it `no-changelog` when it genuinely needs none.
- `mise run changelog` checks the fragments and prints them as they will read.
- `scripts/changelog.py release X.Y.Z` writes the dated section and removes the fragments. The
  release workflow refuses a version whose section is missing or unfinished.
