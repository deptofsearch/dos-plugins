# Lead intake in n8n: build plan

Status: approved 2026-12-21, with the recommended choices. Covers the last n8n piece of phase 9 from
`plugin-architecture.md` item 11: the `DoS - Lead Intake` webhook that every site's DoS Leads
plugin sends to. It builds on `lead-ledger-n8n-plan.md` (the ledger, `Ledger - Write`, the
backup and the error alert, all built).

Never in this plan or any later one: Follow Up Boss or any outside CRM (standing rule, 2026-12-21). Not in this plan: the daily digest (phase 10, its
own plan, after the legal review), and the DoS Leads WordPress plugin itself (its own plan; this
one fixes the contract it has to meet).

## What the intake does

```
site ──POST, signed──> DoS - Lead Intake ──> check signature (Neon) ──> Ledger - Write ──> reply
```

1. Receive the POST with its body exactly as sent.
2. Check that the signature is right for the site and is under 5 minutes old.
3. Store the lead through `Ledger - Write`.
4. Reply. A 200 means the lead is stored, and only then.

Every lead it stores gets `route_status = 'pending'`. Nothing reads that column: no lead is ever
sent from the ledger to Follow Up Boss or any other CRM.

## The contract with the sites

**Request:** `POST` to the intake URL (`DOS_LEADS_URL` in the site's `wp-config.php`), body the
`dos.lead/1` envelope as UTF-8 JSON, at most 64 KB, with:

- `Content-Type: application/json`
- `X-DoS-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "t.body", keyed with DOS_LEADS_KEY>`,
  made fresh on every attempt.

The site is identified by `site.key` in the body, which must match `DOS_LEADS_SITE`. The intake
uses it only to look up the key, then trusts it once the signature checks out.

**Replies**, and what the site does with each:

| Reply | Meaning | Site does |
|---|---|---|
| `200 {"ok":true,"duplicate":false}` | Stored | Mark sent, clear the body |
| `200 {"ok":true,"duplicate":true}` | Already stored earlier | Same as above |
| `400 {"ok":false,"reason":"…"}` | The envelope is wrong (the reason says how) | Mark failed, admin notice; retrying won't help |
| `401 {"ok":false,"reason":"…"}` | Bad or stale signature, or unknown site | Retry later (a clock or key problem may be fixed); after a day, mark failed |
| `413` | Body over 64 KB | Mark failed |
| `503` or no answer | Ledger unreachable or n8n down | Retry on the usual backoff |

Sites should wait up to 20 seconds for a reply: Neon's free plan sleeps after 5 idle minutes and
takes a few seconds to wake.

## Site keys

Each site gets its own random key. The intake has to read it to check signatures, so it is
stored, not hashed.

- **Where:** a third ledger table, `lead_sites`: `site_key`, `secret`, `active`, `created_at`,
  `retired_at`. Signatures are checked in Postgres with the `pgcrypto` add-on (available on Neon,
  not yet turned on), so the keys never appear in an n8n workflow, a run log or this repository.
- **Rotation:** a site may have two active keys at once. Add the new key, change the site's
  `wp-config.php`, then retire the old one.
- **Making a key:** the owner runs one statement in Neon's SQL editor that generates the key and
  stores it, then copies it into that site's `wp-config.php` by hand. The key isn't pasted into
  chat or written anywhere else.
- **Backups:** the nightly backup exports `people` and `lead_events` only, never `lead_sites`.
  A lost key is replaced, not restored.

## The workflow

All in the DoS Leads folder, no Code nodes.

1. **Webhook:** `POST`, path `dos-lead-intake`, "Raw Body" on, responding from Respond to Webhook
   nodes. The body arrives as a file.
2. **Body to text:** Extract From File copies the file into a field as base64, so the signature
   is checked against the exact bytes sent, not re-encoded JSON.
3. **Check the request** (one Postgres query, with the base64 body and the signature header as
   query parameters):
   - body over 64 KB → `413`
   - body not JSON, or no `site.key` → `400`
   - unknown or retired site, malformed header, time more than 5 minutes off, or no active key
     whose HMAC matches → `401`, the same reason text for all of them so a caller learns nothing
     about which part failed
   - otherwise it returns the parsed envelope
4. **Store it:** call `Ledger - Write` with the envelope. Its `ok: false` → `400` with its reason.
   Its success → `200` with `duplicate`.
5. **If Neon can't be reached** in step 3 or 4 (after the Postgres node's 3 tries), the workflow
   answers `503` and then fails, so the error alert emails the owner (at most once an hour).

A wrong signature or a bad envelope is an answer, not a failure: it does not set off the alert.
A burst of 401s from one site most likely means a key or clock problem there, and shows up in
that site's DoS Leads admin screen.

## Privacy and logs

- The intake saves **no run data for successful runs** and keeps failed runs only until the
  execution sweep clears them (7 days). Lead details then live in the ledger, not in n8n.
- `Ledger - Write` is set the same way.
- Nothing from the body is written anywhere before the signature checks out.

## Tests

Before publishing, the check query is run in Neon's SQL editor against a test key, inside a
transaction that is rolled back:

| Test | Expected |
|---|---|
| Correct signature, fresh time | envelope returned |
| Body changed by one character | `401` |
| Time 6 minutes old | `401` |
| Unknown `site.key` | `401` |
| Retired key | `401` |
| Second active key (rotation) | envelope returned |
| Not JSON | `400` |
| 65 KB body | `413` |

After publishing, a test workflow signs test leads with the `test` site's key and sends them to the
live URL: a new lead, the same lead again, a bad signature, a bad envelope. It then checks the
ledger and deletes the test rows. The `test` key is retired once this passes.

## Order and approvals

1. Turn on `pgcrypto` and create `lead_sites` in Neon (`lead-sites-schema.sql`, in this
   folder).
2. The owner makes the `test` site key in Neon's SQL editor.
3. Build `DoS - Lead Intake` unpublished, and run the check-query tests.
4. **The owner approves publishing.** Publish `Ledger - Write`, then the intake. From this point
   the URL is live, but only holders of a site key can store anything.
5. Run the live tests, delete the test rows and retire the `test` key.
6. Restore test of the backup (from the ledger plan), before phase 10.
7. FSBO goes first, when DoS Leads 0.1.0 is released: its key is made, its `wp-config.php` is
   updated, and agent requests run through the intake alongside the existing email for a week.

## Choices made

- **Site keys** live in the Neon table `lead_sites` and are checked in Postgres, not kept as n8n
  credentials.
- **Successful-run logs:** none kept.
- **Body size limit:** 64 KB (a lead is about 2 KB).
