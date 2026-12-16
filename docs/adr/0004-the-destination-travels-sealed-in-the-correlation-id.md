# 4. The destination travels sealed in the correlation id

Date: 2026-12-16

- Status: Proposed
- Related: 0003, 0005; Bridge ADR 0020

## Context

The collector (ADR 0003) receives a finished result and must know whose folder
it belongs in. Without a job table in Nextcloud, that destination has to travel
with the job. The contract offers `correlationId` on every generation request:
a client-chosen string of at most 255 characters, unique within a batch, and
returned on every result line.

Putting the destination there in the clear, as `<userId>.<folderId>`, fails in
three ways:

- **Forgery.** Anyone who can submit with the application's key could choose any
  user's folder as the destination.
- **Personal data.** A Nextcloud user id is personal data, and `correlationId` is
  shown wherever Epistola shows a job.
- **Parsing.** Nextcloud user ids may contain dots, spaces and `@`, so no
  separator is safe.

The Bridge learnt the same lesson four times before writing it down: an
identifier that leaves the system ends up in logs, error bodies and printed
letters (Bridge ADR 0020).

## Decision

**The destination is sealed with authenticated encryption:**

    correlationId = "nc1." + keyId + "." + base64url(nonce ‖ ciphertext ‖ tag)

- The plaintext is a compact encoding of the user id, the target folder's file
  id, and, for a batch, the row number.
- The cipher is XChaCha20-Poly1305, from PHP's built-in sodium extension.
- The key is generated when the app is enabled and kept in Nextcloud's app
  configuration, marked sensitive. `keyId` allows rotation: the collector keeps
  old keys until their jobs can no longer arrive.

**Length budget:** 24 bytes of nonce, 16 of tag, and a plaintext of at most about
95 bytes (a 64-character user id, a file id and a row number). That is about 180
characters after base64url, inside the 255 limit.

**What unsealing proves:** that this Nextcloud's app created the job. A result
that does not unseal is not ours (ADR 0003).

## Consequences

- Epistola never sees the user id or folder id in the clear. Support staff see
  an opaque value. To find a job from Nextcloud's side, the admin page can
  unseal a `correlationId` that is pasted in.
- A forged destination fails authentication and is dropped.
- Losing the key means results already submitted can no longer be delivered.
  The key belongs in the instance's backups like any other app configuration.
- Interactive jobs carry the same sealed value. The browser never receives it
  (ADR 0007).
- Needs proving: that Nextcloud's app configuration marks a value sensitive in
  the versions supported, and what that protects against.
