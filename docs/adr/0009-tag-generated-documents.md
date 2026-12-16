# 9. Tag generated documents

Date: 2026-12-16

- Status: Proposed
- Related: 0003, 0005

## Context

Organisations want rules for the documents they produce: keep decisions for
seven years, let a colleague approve a letter before it is sent, restrict who may
open a category of document. Nextcloud already has these features, and several
of them act on **collaborative tags**:

- the retention app deletes files carrying a tag after a set time;
- Flow (file access control) can block access to tagged files;
- the Approval app runs an approval step on files carrying a tag.

## Decision

**The collector tags every document it writes:**

- `epistola`, on every generated document;
- `epistola:<catalog>/<template>`, naming the template it came from.

The tags are system tags, visible and assignable, created when the app is
enabled. The admin can choose an extra tag per template, such as "to approve".

## Consequences

- Retention, access rules and approval work on generated documents with no code
  in this app.
- Generated documents can be found by tag in Files and in search.
- The template tag names a template, not a person; it carries no personal data.
- The behaviour of the retention, access control and Approval apps on these tags
  has to be checked against the Nextcloud versions supported.
