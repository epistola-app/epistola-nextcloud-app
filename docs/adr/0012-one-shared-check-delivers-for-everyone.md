# 12. One shared check delivers for everyone

Date: 2026-12-29

- Status: Proposed
- Related: 0003, 0004, 0005, 0007

## Context

Two things are wanted at once: nothing to set up beyond the connection, and a
hundred people creating documents at the same time.

What 0.1.0-beta.1 does falls short of both:

- **It is slow without setup.** The background job of ADR 0003 delivers at the
  next run of Nextcloud's cron, up to five minutes away. Delivery within seconds
  takes a crontab line or a service, which an administrator has to add as root.
- **It asks Epistola per document.** Every open return page makes two requests to
  Epistola (`listGenerationJobItems`, `getGenerationJobStatus`) every two
  seconds. A hundred pages make about a hundred requests per second. The contract
  has the collect feed so that nobody has to: one request returns the finished
  documents of everyone, with all that is needed to handle them except the PDF.

## Decision

**A whole Nextcloud asks Epistola with one check at a time, and the pages people
wait on start it.** No status request is made per document.

1. **The page asks only Nextcloud.** A document is ready when its file is in the
   folder. It failed, expired or did not fit when the app's notification for that
   request says so. Both exist already, so nothing is remembered for the page.
2. **A check that finds nothing tries to deliver.** It takes the connection's
   lease. If another holds it, the page hears "not yet" at once. If it gets it,
   it collects, and delivers every result the feed returns, whoever it is for.
3. **Downloads go one at a time**, one per document, as the contract has it, and
   so do the deletions that follow.
4. **The lease is one row per connection in Nextcloud's database**: held until a
   moment. It is taken with a single conditional `UPDATE`, which only one request
   can win, on any number of servers. The holder extends it with every document
   and stops when it finds it lost. Releasing it sets that moment two seconds
   ahead, which is also the least time between two checks. If the holder dies, it
   runs out after a minute.
5. **A turn is short.** A page's request stops delivering after about ten seconds
   and the next page's check goes on, so no page hangs on other people's work.
6. **Files are saved as their owner.** While it handles a result, the request acts
   as the user the destination names (`IUserSession::setVolatileActiveUser`), and
   afterwards as itself again, also when it fails.
7. **The page proves whose document it is.** When a person starts a document,
   Nextcloud gives their browser a proof, encrypted and signed by Nextcloud, of
   the request, the user, the folder and an end date. It is not the
   `correlationId`. The page sends it with every check. Only without a proof, as
   in another browser, does Nextcloud ask Epistola, once, and issue one.
8. **All servers are one node to Epistola.** Only one collects at a time, so the
   node id is the instance's, without the hostname. Partitions then have no other
   node to move to.
9. **The background job drains and stops.** It no longer listens for four minutes.
   It delivers for those who closed the page. `occ epistola:collect` stays, takes
   the same lease, and is not needed for speed.
10. **Pages slow down**, from every two seconds to every ten, so a hundred of them
    ask Nextcloud about ten times per second.

## Consequences

- An administrator enters the URL, the tenant and the API key, and is done. No
  crontab line, service or shared cache such as Redis is needed. Background jobs
  set to Cron become a recommendation.
- Epistola gets at most one collect request every two seconds from a whole
  Nextcloud, however many people wait, and none from pages when nobody does.
  Beside those: one request to start each document, one to download it, and one to
  delete it.
- The app gets its first table. It holds one row per connection and nothing about
  documents, so Nextcloud still stores no jobs (ADR 0003).
- A person's request does work for others. That is bounded in time, and the
  others' names, folders and documents never enter its response.
- In a peak the last person waits for those before them.
- This amends ADR 0003 (who runs the collector, and the node id) and ADR 0007
  (how the return page learns the outcome) once accepted.

## Measured, and still to prove

Measured on 2026-12-29 on Nextcloud 35.0.4 with SQLite and no shared cache,
against a stand-in Epistola that answers at once, with PDFs of 5 KB:

- One run of the collector as it is delivered 100 documents to 100 users in 2.6
  seconds, with 2 collect requests, 100 downloads and 100 deletions.
- A file saved and tagged for one user during another's request was recorded in
  the activity log as the other's doing. Acting as the owner corrected the tags'
  entries. The entry for the new file itself was then missing.

To prove before this is accepted:

- a hundred pages at once, on SQLite, MariaDB and PostgreSQL, never hold two
  leases, and every document arrives once;
- a holder killed halfway loses nothing;
- acting as the owner works in a web request, including with server-side
  encryption, and the new file's entry appears in the activity log;
- a real Epistola Suite keeps every partition with one node id when requests come
  from different servers.

## Considered and not chosen

- **A service or crontab line for a constant collector.** The fastest, and what
  Nextcloud's manual describes for AI workers, but an app cannot install it.
- **A shared cache for the lease and the proof.** Large installations have one;
  requiring it is setup.
- **Each page fetches its own document.** Simple, and it saves as the right user
  by itself, but it brings back a status request per document.
- **A placeholder PDF in the folder until the document is ready.** It delivers
  nothing sooner, and can be mistaken for the document, by people and by apps that
  act on new files.
