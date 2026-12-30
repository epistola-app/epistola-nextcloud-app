# 12. One shared check delivers for everyone

Date: 2026-12-29

- Status: Accepted; point 8 replaced by 0013
- Related: 0003, 0004, 0005, 0007, 0013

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
3. **Downloads go one at a time**, one per document, as the contract has it.
   Epistola's copies are deleted one at a time as well, after the results are
   acknowledged and the lease is given back, so only the page that delivered waits
   for that. One turn's deletions can therefore run beside the next turn's
   downloads. A process that dies in between leaves copies for Epistola's own
   retention to remove.
4. **The lease is one row per connection in Nextcloud's database**: held until a
   moment. It is taken with a single conditional `UPDATE`, which only one request
   can win, on any number of servers. The holder extends it with every document
   and stops when it finds it lost. Releasing it sets that moment two seconds
   ahead, which is also the least time between two checks. If the holder dies, it
   runs out after two minutes, which is longer than handling one document can take.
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
8. *Replaced by ADR 0013: each server is a node, with its own lease.*
   **All servers are one node to Epistola.** Only one collects at a time, so the
   node id is the instance's, without the hostname. Partitions then have no other
   node to move to.
9. **The background job drains and stops.** It no longer listens for four minutes.
   It delivers for those who closed the page. `occ epistola:collect` stays, takes
   the same lease, and is not needed for speed.
10. **Pages slow down**, from every two seconds to every ten after about a minute, so
    a hundred of them ask Nextcloud fifty times per second at first and ten later.
11. **One document that fails holds up nobody else's.** The results behind it are
    delivered, but not acknowledged, because Epistola's cursor would pass the one
    that failed. It is tried again after thirty seconds and then every minute, and
    given up after two hours: longer than the hour for which Nextcloud keeps the lock
    of a process killed while it wrote a file. Three failures in a row end the turn,
    as they are no longer about one document.

    Until the cursor moves on, Epistola sends those results again. So the app keeps
    which sequence numbers failed and which behind them are handled, in its settings,
    at most a thousand, and nothing when nothing fails. That is the state of a cursor,
    not of jobs: no document, user or folder is in it, and losing it only costs a look
    at files that are there already.
12. **A busy database is tried again, and no transaction is left open.** Nextcloud's
    tagging does not roll back when a statement in it fails. Without this, one such
    failure made the release of the lease fail as well, and everyone waited two
    minutes for it to run out.
13. **The tag comes last.** A file that is there without its tag was left by a process
    that died. Its delivery is finished: the content completed where needed, the
    person told if they were not yet, and the tag set.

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
  (how the return page learns the outcome).

## Measured, and still to prove

Measured on 2026-12-29 on Nextcloud 35.0.4 without a shared cache, against a
stand-in Epistola that finishes a document four seconds after its start and takes
20 to 50 ms per call. A hundred users each started a document at the same moment,
and a hundred pages waited as the return page does:

| | SQLite | PostgreSQL, two web servers | MariaDB |
| --- | --- | --- | --- |
| Last page told, after its start | 12.6 s | 18.8 s | 18.1 s |
| Collect requests | 9 | 9 | 13 |
| Status requests | 0 | 0 | 0 |
| Most delivery requests at once | 1 | 1 | 1 |
| Documents delivered, each once | 100 | 100 | 100 |

- Every file was created by its owner according to the activity log, belonged to
  them, and carried both tags. Every user got one notification.
- A collecting process killed after 13 of 100 documents lost and doubled nothing.
  The pages went on when the lease had run out, and the last one was told 144
  seconds after the kill. The interrupted download was the only one made twice.
- With another program writing to SQLite every 3 ms, a first version told 2 of 100
  people and then stood still, with its lease held. That is where point 12 comes
  from; with it, all 100 were told within 16 seconds. The runs in the table did not
  show the fault, although they had it.
- Deleting Epistola's copies afterwards rather than in between made no measurable
  difference here: the last page was told after 15.0 and 14.9 seconds, against 15.0
  and 15.9, with deletions of 20 ms. It is kept because a copy now stays until its
  result is acknowledged, and a slow deletion holds up nobody else's document.
- With both changes, two more runs on PostgreSQL (one web server) told all 100 after
  14.6 and 15.5 seconds, and all 200 documents carried both tags.
- With server-side encryption on, all documents arrived, were encrypted on disk and
  readable to their owners.
- In a browser: a document was shown 0.7 seconds after it was finished, without a
  status request; the same page in another browser cost one; another user was told
  the document does not exist; a failed document was told as such.

Against a real Epistola, the released Suite 2.2.2 with its demo catalog, on
2026-12-30 (SQLite, on a computer busy with other work):

- One person filling in the form in a browser had the letter 2 to 6 seconds after
  submitting. That Suite looks for new work every five seconds.
- A hundred people submitting their form within a second had theirs after 11.8
  seconds at most, each once, complete, tagged and created by themselves.
- A letter whose page was closed was delivered by the background job.
- It showed two faults the stand-in had hidden. Suite 2.2.2 implements contract 2.1,
  without the address for a data contract, so no document could be started. And file
  names carried the first eight characters of the request id, which are its clock: a
  second document of the same name within about a minute was taken for the first, not
  saved, and deleted from Epistola. Both are fixed.

A second round the same day, with the same Suite and a Nextcloud on MariaDB with two
web servers:

- All ten templates of the demo catalog, a recipient from the contacts, and the whole
  flow in Firefox, WebKit and Chromium.
- A shared folder, a team folder and external storage; a folder renamed, deleted or
  no longer shared while waiting; a full quota; a cancelled form; a document that
  failed in Epistola; a disabled account.
- A hundred people at once over both servers: told after 16 seconds at most.
- Epistola restarted while ten people waited: all told after about 35 seconds.
- A collector killed while it wrote a file. That stopped everyone: Nextcloud keeps
  the lock on such a file for an hour, and results were handled strictly in order.
  Points 11 and 13 come from it. With them, the 83 others in that queue were
  delivered at once, and the locked one when its lock was gone (its expiry was set
  back for the test). In a new run, killed after 14 of 100, all were told after 162
  seconds at most, 120 of them the lease running out.

Still to prove: a production Nextcloud, with its size and its other apps.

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
