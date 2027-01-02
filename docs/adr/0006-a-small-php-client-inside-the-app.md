# 6. A small PHP client inside the app

Date: 2026-12-16

- Status: Superseded by 0014
- Related: 0002, 0003

## Context

The Epistola contract generates clients for Kotlin/Spring, Jakarta, .NET, Python
and Node.js (`epistola-contract/contracts/api/clients/`). None is PHP. Each is
openapi-generator output plus hand-written code: identity headers, API-key
authentication, RFC 9457 problem details, NDJSON result collection with partition
routing, and client-side JSON Schema validation.

A Nextcloud app runs inside Nextcloud's PHP process and shares its autoloader.
openapi-generator's PHP clients bundle Guzzle by default, and the server ships
its own. Two Guzzles in one process clash unless the app's copy is renamed into
its own namespace with a tool such as php-scoper.

The app needs only a few operations:

| Operation | For |
| --- | --- |
| list catalogs and templates | the template picker |
| `getTemplateDataContract` | sending only the fields a template declares (ADR 0008) |
| `generateDocument`, `generateDocumentBatch` | submitting, interactively or not |
| `getGenerationJobStatus`, `listGenerationJobItems` | the interactive return page (ADR 0007) |
| `collectGenerationResults` | the collector (ADR 0003) |
| `downloadDocument`, optionally `deleteDocument` | fetching the PDF, and not keeping a second copy |

## Decision

**A small hand-written client inside the app**, for those operations only, built
on Nextcloud's HTTP client (`OCP\Http\Client\IClientService`) and bundling no
HTTP library.

- Collection runs as a single node, so partition routing is not implemented.
  The client accepts gzip only.
- It sends the identity headers the contract's clients send, and the same
  `User-Agent` grammar.
- It is tested against the contract's mock server and conformance scenarios, in
  CI, so drift from the contract shows up as a failing build.

**It moves to the contract repository** as a generated `clients/php` once a
second PHP user appears, or the app needs much more of the API.

## Consequences

- No dependency clash with the server, and the app releases on its own.
- A few hundred lines can drift from the contract between conformance runs.
- The hardest part, collection, is written here first. Moving it to the contract
  later means moving its tests with it.
