# 13. Each server is a node of Epistola

Date: 2026-12-30

- Status: Accepted
- Related: 0003, 0005, 0012

## Context

ADR 0012 made all servers of a Nextcloud one node to Epistola, collecting one at a
time. Epistola is made to divide the work itself: every node has a share of the
partitions, and a document's `routingKey` decides which node gets its result. One
node for all servers leaves that unused, and lets one server work while the others
wait.

Epistola expects nodes that ask all the time. Ours ask only while someone waits, or
when cron runs. With Suite 2.2.2, two nodes and its own settings, over HTTP:

- A node that fell silent kept its share for 61 seconds. Results in it reached
  nobody until then.
- The other node acknowledged its own result on the call that gave it that share. A
  result in it that nobody had acknowledged was never delivered again. That is
  epistola-suite#1610, until then only shown by a test inside the Suite.

## Decision

**Each server is a node, and the servers of a Nextcloud look after each other's
share.** They still have one Epistola application (ADR 0005).

1. **The node id is the instance id and a hash of the server's host name.** The
   lease of ADR 0012 is per connection and node, so each server collects for itself,
   one process at a time, beside the others.
2. **A document comes back to the server it was started on.** The app sends a random
   `routingKey` that falls in that server's share, computed as the contract
   prescribes. With one server, or while the share is not known, it sends none.
   This is for speed only: nothing depends on where a result arrives.
3. **Whoever collects does it for quiet servers too**, under their node id and with
   their lease, once they have not asked for five seconds. Nobody waits for a server
   that has no visitors or was switched off.
4. **No server drops out while another may acknowledge.** Before a collect call, a
   server asks once on behalf of every other one that has not asked for thirty
   seconds, and that took part when its results were fetched. Its share is then
   never one it did not have when it fetched them.
5. **A server that comes back waits until no other is delivering.** It gets a part
   of what they had, and with it any result they are handling. It takes all their
   leases for that one call.
6. **What a node has failed or handled ahead** (ADR 0012, point 11) is kept in its
   lease row, and forgotten once Epistola no longer sends it to that node.

## Consequences

- Epistola gets at most one collect request every two seconds per server that people
  wait on, and one every five seconds or so for one that is quiet. With one server
  nothing changes.
- While a server is delivering, one that comes back waits for its turn to end, at
  most about ten seconds and one document. Its people's documents are delivered by
  the others meanwhile.
- A server that is replaced under another host name is looked after until nobody has
  waited for two minutes.
- The lease table has a row per connection and server, with the time it last asked,
  its partitions and its backlog. Still nothing about documents, users or folders.
- Point 4 relies on Epistola giving a node that stays no other's partitions while
  all others stay. That is what consistent hashing does, and how Suite 2.2.2
  behaves. When epistola-suite#1610 is fixed, point 4 can go.
- Points 3 to 5 are in one class, `Servers`, with their time limits. All of these
  follow from the minute after which Epistola gives a silent node's share away. If
  that setting changes in Epistola, `SILENCE_SECONDS` has to follow.
- The servers' clocks must agree to within about ten seconds.
- This replaces point 8 of ADR 0012, and "one check at a time" there now holds per
  server.

## Shown

- A simulation with three servers that ask at any moment, work at the same time, get
  stuck, fall silent and are killed, against an Epistola that loses results as
  described above (`SeveralServersTest`). In sixty random runs nothing was lost or
  handled by two at once. Without point 3, 4 or 5 it fails.
- With Suite 2.2.2 and a Nextcloud 35.0.4 on MariaDB with two servers, on a computer
  busy with other work. A hundred people at once over both: all told within 19.2
  seconds while the servers did not know their shares yet, and within 10.2 seconds in
  the next run, when they did. All 200 files were whole, tagged and announced once.
  Repeated after the code was split into classes: 13.2 and then 17.1 seconds. One node
  for both servers took 16 (ADR 0012). So at this size, on this computer, no gain in
  speed is shown.
- The collector on one server killed after 13 of 100: all told, the last after 137
  seconds, 120 of them its lease running out.
- A server switched off just after ten people submitted their form there: the other
  one had delivered all ten after 7.2 seconds.
- Epistola put all ten of those in the share of the server they were started on.
- The table and its queries work on SQLite and PostgreSQL as well.

Still to prove: more than two real servers, and a production Nextcloud.
