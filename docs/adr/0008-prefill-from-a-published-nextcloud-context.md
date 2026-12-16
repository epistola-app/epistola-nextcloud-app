# 8. Prefill from a published Nextcloud context

Date: 2026-12-16

- Status: Accepted (amended 2026-12-16)
- Related: 0007; Bridge ADR 0015

## Context

Nextcloud knows a lot that a letter needs: who is writing (the user's profile),
to whom (Contacts), about which appointment (Calendar), from which file or
folder, and the organisation's own details. A classic app reads all of it
in-process (ADR 0002).

The hard part is not gathering it but matching it to each template's data
contract. Three ways were considered:

- **Match by field name.** Fragile: `naam`, `name` and `recipientName` all mean
  the same, and `name` means different things in different templates.
- **A mapping per template**, set by an admin. Flexible, but every template needs
  configuring before it can be used.
- **A published data shape that templates are designed against.** The Bridge
  did this for StUF-DCR (Bridge ADR 0015). The demo template `simple-letter`
  already expects `sender`, `recipient`, `subject` and `body`.

## Decision

**The app sends a published "Nextcloud context" that templates bind to:**

```json
{
  "sender":       { "name": "…", "email": "…", "phone": "…", "organisation": "…", "role": "…" },
  "recipient":    { "name": "…", "organisation": "…", "address": { "street": "…", "postalCode": "…", "city": "…", "country": "…" }, "email": "…" },
  "appointment":  { "title": "…", "start": "…", "end": "…", "location": "…" },
  "organisation": { "name": "…", "address": { … }, "signatory": "…" },
  "file":         { "name": "…", "folder": "…", "tags": ["…"] }
}
```

- `sender` comes from the user's profile, and `organisation` from the admin
  settings. Both are always sent.
- `recipient` and `appointment` are filled only when the person picked a contact
  or an event. The app's own page asks for them **before** the form, because
  Epistola's form cannot look anything up in Nextcloud.
- `file` is filled when the document was started from a file or folder.
- A data file, a spreadsheet row or a Tables row supplies its own fields, at the
  top level, alongside the context.

**Only what the template declares is sent.** The app reads the template's data
contract with `getTemplateDataContract`, one self-contained JSON Schema per
catalog release, and drops every prefilled field the schema does not declare. A
contact's details are a third party's personal data. A template without a
contract comes back as `{}`, which accepts anything; for those, only `sender`,
`organisation` and `file` are sent.

The shape is versioned and documented where template authors look, not only in
this repository.

## Consequences

- A template designed for the shape works with no configuration.
- Existing templates with other field names show empty fields on the form; the
  person fills them in. A per-template mapping can be added later if that proves
  common.
- The application's key needs `TEMPLATE_VIEW` to read data contracts (ADR 0005).
- A schema with `$ref`s into `$defs` must be followed when filtering. The
  contract says to follow a field's `$ref` rather than build the path from a
  data type's key.
- Changing the shape is a breaking change for templates and says so in the
  changelog.

## Amendment, 2026-12-16: the shape follows Epistola's postal address

Building against the Suite's demo catalog showed the shape above would have been
refused, not merely ignored. The catalog's `postal-address` data type, which
`simple-letter` uses for both `sender` and `recipient`, is flat:
`{name, address, city}`, with `address` the street line as a string. A nested
`address` object is the wrong type there.

So `sender` and `recipient` are one flat shape, a superset of that type:

```json
{ "name": "…", "address": "Dorpsstraat 1", "postalCode": "…", "city": "…", "country": "…",
  "email": "…", "phone": "…", "organisation": "…", "role": "…" }
```

`organisation` takes the same address fields plus `signatory`. A top-level `date`
carries today, `YYYY-MM-DD`, which the person can change on the form. `file` is
`{ "folder": "…" }` for now. `appointment` is not built yet.

**Filtering is by type as well as by name.** A value the contract declares with
another type, or outside its `enum`, is dropped, so the form asks for it instead
of Epistola refusing the request. The filter follows `$ref`, `anyOf`, `oneOf`,
`allOf`, `const`, `enum`, `type` (nullable unions included), `properties`,
`additionalProperties` and array `items`. An object that declares no properties
keeps what it is given.

A template without a contract receives `sender`, `organisation`, `file` and
`date`: nothing about a third party.

What reached Epistola in the local run, for `simple-letter` with a contact as
recipient: `sender {name, address}`, `recipient {name, address, city}` and
`date`. The contact's email, postal code and organisation were not sent,
because the contract does not ask for them.
