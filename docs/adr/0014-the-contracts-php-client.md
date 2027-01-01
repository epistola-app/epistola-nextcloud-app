# 14. The contract's PHP client, in a namespace of our own

Date: 2027-01-01

- Status: Accepted
- Supersedes: 0006
- Related: 0002, 0003, 0011, 0012, 0013, and the contract's ADR 0016 (a PHP client without
  package dependencies)

## Context

ADR 0006 kept a small client of our own in the app, because the contract had none for
PHP. The contract has one since 2.2.0-rc.4: `epistola/client`, generated from the
specification and held to the same conformance scenarios as the other clients. It needs
no packages, and sends its requests through an interface the host implements. It needs
PHP 8.5.

Nextcloud 35 runs on PHP 8.3, 8.4 and 8.5, and not on 8.6.

## Decision

**The app uses the contract's client, and requires PHP 8.5.**

1. **It stays behind `EpistolaApi`.** `ClientEpistolaApi` turns the client's models and
   exceptions into the app's own. The collector, the document starter and their tests do
   not know which client is used.
2. **Requests go through Nextcloud's HTTP client**, in `NextcloudTransport`, so its
   proxy, certificates and rule on local addresses apply. It uses `request()`:
   `sendRequest()` replaces our `User-Agent` and throws on an error answer.
3. **The app ships a copy under `OCA\Epistola\Vendor\Epistola\Client`.** All apps share
   one PHP process, and another app may ship another version. Nextcloud loads `lib/`
   itself, so the copy needs no Composer autoloader.
4. **`scripts/contract_client.py` makes the copy**, from the zip on the contract's GitHub
   release. It names one version and its SHA-256, and refuses anything else. The copy is
   not in Git. php-scoper was not needed: there is one namespace to rename.
5. **The collector stays ours.** The client's own acknowledges a batch once all of it is
   handled. Ours decides per result, collects for other servers, and is continued by other
   processes (ADR 0012, 0013). It needs a single collect call with an acknowledgement of
   its choice, and the client has no public operation for that. `CollectFeed` makes that
   call with two of the client's internal classes until it has.

## Consequences

- **A Nextcloud 35 on PHP 8.3 or 8.4 cannot run the app any more.** The official
  Nextcloud image has PHP 8.5.
- A new operation is a method call, and the models follow the contract.
- The models are stricter than our own code was: an answer that lacks something the
  contract requires is refused. Suite 2.2.2, which implements contract 2.1, answers what
  they require for every operation the app uses.
- Redirects are not followed any more. Nextcloud's client did, but it turns a redirected
  `POST` into an empty `GET`: lists could be read, and no document could be started. Now
  Test connection says that the URL redirects.
- A new version of the client is a change of two lines. Because of `CollectFeed` it has to
  be tried, not assumed: `ApiClient::send()` and `Json::decode()` may change without notice.
- Building the app needs GitHub, for a file of 0.4 MB. The package grows to 0.7 MB.
- `Partitions` stays too. It is kept between requests, and the client offers its
  calculation only on a collector that has just polled.

## Shown

With the built package in Nextcloud 35.0.4, against the released Suite 2.2.2, on 2027-01-01,
with 2.2.0-rc.4 of the client:

- Two documents started with `occ epistola:generate` were delivered by `occ
  epistola:collect`, and did not come again.
- A letter was started, completed on Epistola's form and delivered in a browser
  (`mise run screenshots`).
- The data contracts of all ten demo templates were read.
- With a local address that is not allowed, a wrong key, a closed port and a server that
  is not Epistola, the collector said which it was. Neither the key nor the data
  of a document was in `nextcloud.log`.
- The client under its original name was loaded in the same process, and both worked.

The contract tests pass against the mock servers of contract 2.1.3 and 2.2.0-rc.5.
2.2.0-rc.5 of the client, which the app ships now, differs from rc.4 in its models only. It
knows the addresses that may show a form in a frame (ADR 0007).

Still to prove: several servers at once. ADR 0013 tested that with our own client; the calls
are the same, and its simulation passes.
