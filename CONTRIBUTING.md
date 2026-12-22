# Contributing to Epistola for Nextcloud

Thank you for your interest. By participating you agree to the
[Code of Conduct](CODE_OF_CONDUCT.md). Report a vulnerability as
[SECURITY.md](SECURITY.md) says, never in an issue.

## Getting started

Install [mise](https://mise.jdx.dev) and a container runtime, then:

```bash
mise install          # Node, pnpm, gitleaks and reuse
mise run setup        # dependencies and the Git hooks
mise run test
```

The [README](README.md) describes the local Nextcloud and the other commands.
Read [`docs/adr/README.md`](docs/adr/README.md) before changing anything
structural.

## A change

1. Branch from `main`: `feat/…`, `fix/…`, `docs/…`, `chore/…` or `refactor/…`.
2. Add tests that fail without the change. Test the Epistola client against the
   contract's mock server (`mise run test:contract`), not only against stubs.
3. Run `mise run format`, `mise run lint`, `mise run test`, and
   `pnpm typecheck && pnpm build` when the front end changed.
4. Add a changelog fragment when the change is notable:
   [`changelog/README.md`](changelog/README.md).
5. Open a pull request. CI must be green.

## Commits

Messages follow [Conventional Commits](https://www.conventionalcommits.org/),
and a Git hook checks them; the body says why. A second hook scans the staged
changes for secrets. Sign your commits.

## Licence

Contributions are licensed under the project's licence, the
[EUPL-1.2](LICENSE). Contributing does not transfer copyright.
