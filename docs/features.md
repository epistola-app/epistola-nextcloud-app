# Features

What Epistola adds to Nextcloud: **documents that come out right every time.**
The house style, the correct legal text and the current template version are
managed in one place, instead of old Word files copied from folder to folder.
Organisations care about four things here: consistency, volume, automation and
accountability.

The phases are a proposal. The first customers decide the order: municipalities
would move automation, retention and approval forward; other organisations would
start with everyday letters and mail merge.

## Phase 1: everyday letters (MVP)

| Feature | Nextcloud hook | ADR |
| --- | --- | --- |
| **New → "Document from template"** in Files. Pick a template, complete it on Epistola's form, the PDF lands in the current folder. | `ITemplateManager` file creator, or a New-menu entry from `@nextcloud/files` | 0007 |
| **Prefill:** sender from the user's profile, recipient from Contacts, organisation details from the admin settings | `IAccountManager`, `OCP\Contacts\IManager`, app config | 0008 |
| **Templates per team:** Nextcloud groups map to Epistola catalogs | admin settings | 0005 |
| **Admin settings:** Epistola connection, organisation details, filename pattern, default folder | declarative or custom admin settings | 0005 |
| **Tagging** of every generated document | system tags | 0009 |
| **Notification** when a document is ready | `OCP\Notification` | 0003 |

## Phase 2: volume and integration

| Feature | Nextcloud hook |
| --- | --- |
| **Mail merge:** a spreadsheet or a Tables table, one PDF per row | file action; Tables API |
| **"Write letter…" from a contact**, with the recipient filled in | contacts menu provider |
| **Drop folder:** a Flow rule generates a document when a JSON or CSV file lands in a folder or gets a tag | Flow operation |
| **Sidebar tab on a generated PDF:** template, version, when and by whom; **regenerate** | Files sidebar tab |

## Phase 3: depends on other apps or on verification

| Feature | Depends on |
| --- | --- |
| **Forms response → document** (confirmation, certificate) | whether Forms announces new responses to apps |
| **Send to recipient** as a public share link with password and expiry, by Nextcloud's share-by-mail | sharing API |
| **Signing** by a signing app, such as LibreSign | the signing app's API |
| **Approval** before sending, by the Approval app on a "to approve" tag | the Approval app (ADR 0009) |
| **Dashboard widget:** my recent documents, forms I started and did not finish | dashboard API; unfinished forms need a way to list a user's open jobs without storing them |
| **Combined PDF** of a mail merge, for printing | merging PDFs in PHP or in Epistola |

## Phase 4: AI, optional and off by default

| Feature | Hook |
| --- | --- |
| **Assistant:** "draft a letter to … with template …". The AI drafts only the free text; a person always reviews it on the form | TaskProcessing task type, or the Assistant's form API |
| **Unified search** for templates by name, starting one from the results. Search providers also become tools of Nextcloud's AI agent | search provider |

Government organisations are cautious about AI. These features must be off by
default and must never render a document no person reviewed.

## Not planned

- **Editing generated documents.** Epistola produces final PDFs. A correction is
  a regeneration with corrected data.
- **DOCX output.** The same scope as the Bridge's SmartDocuments drop-in: PDF
  only.
- **Building templates in Nextcloud.** Templates are designed in Epistola.
