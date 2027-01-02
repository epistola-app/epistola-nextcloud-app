# Working on Epistola for Nextcloud

A classic Nextcloud app (PHP, Vue) that creates documents with Epistola. App id
`epistola`. It is in its design stage: no code yet.

Read [`docs/adr/README.md`](docs/adr/README.md) before changing anything
structural. Every material decision is recorded there, and ADRs are never
silently rewritten: amend or supersede them, and update the index.

## The rules this design rests on

**Nextcloud stores no jobs.** The app keeps no job table and polls no job.
Epistola holds the job and the cursor; the destination travels with the job,
sealed (ADR 0003, 0004). A change that adds per-job state in Nextcloud reverses
an ADR and needs a new one.

**The destination is personal data.** The sealed `correlationId` hides a user id
and a folder id from Epistola. Never log it unsealed, never put the user id in
the clear into anything sent to Epistola, and never send `correlationId` to the
browser.

**Never assume one Epistola.** Everything is keyed by connection id: settings,
the sealed destination, the collector, the return URL. Every template selection
carries its environment. The first release configures one connection, but no
code may rely on that (ADR 0005).

**Only this app collects under its Epistola application.** A second collector
on the same application takes a share of the partitions, and those results never
reach Nextcloud (ADR 0005). A result that does not unseal is not ours: count it,
acknowledge it, drop it.

**Acknowledge only what is handled.** The collector acknowledges up to the last
result it wrote, or deliberately skipped. Everything after is delivered again.

**Testing a wire format against your own reading of it proves nothing.** Test
the Epistola client against the contract's mock server and conformance
scenarios, not against hand-written stubs alone.

## Commands

```bash
mise run test              # PHPUnit, in the tools container (bin/tool)
mise run lint              # php-cs-fixer --dry-run and Psalm
mise run format            # php-cs-fixer
pnpm typecheck && pnpm build
mise run changelog         # check the changelog fragments and print them
mise run secrets           # gitleaks over the whole history
mise run licences          # REUSE
local/setup.sh             # local Nextcloud on :8080 against a Suite on :4000
```

`lib/Vendor` holds the contract's PHP client, renamed into this app's namespace (ADR 0014).
It is not in Git: `scripts/contract_client.py` fetches the version it names. Never edit it, and
keep it behind `lib/Epistola`.

PHP is not installed on the host: `bin/tool <command>` runs it in
`local/tools/Containerfile`. TypeScript stays on 6 until Volar supports 7. pnpm
refuses packages younger than its minimum release age; pin an older version
rather than relax the policy.

## Conventions

- **Conventional Commits.** The body says *why*, and records what turned out to
  be wrong as readily as what was built.
- **Add a changelog fragment** under `changelog/unreleased/` with every notable
  change ([`changelog/README.md`](changelog/README.md)). `CHANGELOG.md` holds
  released history only; nobody edits it by hand.
- **ADRs for material decisions**: product, architecture, security, reliability,
  delivery. `Proposed` is a legitimate status for a design not yet built.
- **Label what is inferred.** Nextcloud's ExApp and template documentation is
  incomplete in places. Research notes say which claims were read in docs or
  source and which were inferred, and `docs/open-questions.md` lists what still
  has to be proven against a running Nextcloud.
