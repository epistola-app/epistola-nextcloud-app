## What and why

<!-- What changes, and why. Link issues: Closes #123. -->

## How it was tested

<!-- The commands you ran and what they proved. Say whether you tried it in a
     running Nextcloud (local/setup.sh). -->

## Checklist

- [ ] `mise run test` and `mise run lint` pass, and `mise run test:contract` when the Epistola client changed
- [ ] `pnpm typecheck && pnpm build` pass when the front end changed
- [ ] A changelog fragment under `changelog/unreleased/` (see `changelog/README.md`), or the PR is labelled `no-changelog`
- [ ] A material decision has an ADR, or amends one, and the index in `docs/adr/README.md` is updated
- [ ] Nothing logs, sends or returns an API key, a user id or an unsealed destination
- [ ] Commits follow [Conventional Commits](https://www.conventionalcommits.org/)
