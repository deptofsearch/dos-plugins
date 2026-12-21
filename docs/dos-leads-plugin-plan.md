# DoS Leads 0.1.0: plugin plan

Status: approved 2026-12-21, with the recommended choices. Covers the WordPress half of phase 9 in
`plugin-architecture.md`: the tier 2 plugin **DoS Leads** and the change to **DoS For Sale By
Owner Core** that sends its agent requests through it. The n8n half is built and live
(`lead-ledger-n8n-plan.md`, `lead-intake-n8n-plan.md`); this plugin has to meet the contract in
`lead-intake-n8n-plan.md`.

Nothing here is written yet. Building it changes no live site; installing it does, and each site
gets its own go-ahead.

## What 0.1.0 does

1. Gives every plugin one function, `dos_lead( $type, $data )`, that turns a lead into a
   `dos.lead/1` envelope and queues it.
2. Keeps the queue in its own table (the outbox), so a lead survives a failed send, a slow
   ledger or a deploy.
3. Sends each lead to the intake, signed, as soon as the page has been answered, and retries on
   a schedule until the intake stores it or a day passes.
4. Shows the queue under **DoS Tools → DoS Leads**, with resend and delete for stuck leads.

Not in 0.1.0: lead events other than FSBO's agent request, Open Houses In and Real Estate Values
Near Me events, DoS Accounts hooks. Those are phases 10–12. Never in any version: sending leads to Follow Up
Boss or any other CRM (standing rule, 2026-12-21).

## Files

```
plugins/dos-leads/
  dos-leads.php                   Header, constants check, updater, boot
  includes/class-dos-github-updater.php   Vendored shared copy (kept identical by test-shared-copies)
  includes/class-config.php       Reads DOS_LEADS_KEY, DOS_LEADS_URL, DOS_LEADS_SITE
  includes/class-envelope.php     Builds and checks the envelope; the event-type list
  includes/class-outbox.php       Table, insert, atomic claim, state changes, cleanup
  includes/class-sender.php       Signs, posts, reads the reply
  includes/class-schedule.php     5-minute and daily cron hooks, cron health
  includes/class-admin.php        DoS Tools page, notices
  includes/functions.php          dos_lead(), dos_leads_ready()
  uninstall.php                   Drops the table and options
  CHANGELOG.md
tests/test-dos-leads-*.php
```

Name, slug and text domain follow the naming standard: **DoS Leads**, `dos-leads`, tag
`dos-leads-v0.1.0`.

## Configuration

Three constants in each site's `wp-config.php`, set by hand, never in this repository and never
in the database:

| Constant | Value |
|---|---|
| `DOS_LEADS_SITE` | The site's key in the ledger, for example `fsbo-<market>`. Lowercase letters, digits and dashes. |
| `DOS_LEADS_KEY` | The site's signing key, made in Neon (see the intake plan). |
| `DOS_LEADS_URL` | The intake's production URL. Must be `https://`. |

The admin page shows whether each is set and well-formed, never the key itself. With any of them
missing, leads are still queued (so none is lost) but nothing is sent, and an admin notice says
which constant is missing.

## `dos_lead()`

```php
$event_id = dos_lead( 'seller.agent_request', array(
    'event_id' => $request_id,          // optional: reuse the caller's own UUID
    'person'   => array( 'email' => $email, 'name' => $name, 'phone' => $phone ),
    'consent'  => array(
        'share_with_agent' => true,
        'contact_by_phone' => true,
        'contact_by_text'  => false,
        'marketing_email'  => false,
        'text'             => $consent_text,   // the exact words the person agreed to
        'text_version'     => 'fsbo-agent-1',
    ),
    'intent'   => 'sell',
    'context'  => array( /* per type, see below */ ),
) );
```

- **Returns** the `event_id` (a UUID) once the lead is queued, or a `WP_Error` if it can't be:
  an unknown type, no valid email, or a body over 64 KB.
- **The plugin adds** `schema`, `occurred_at` (now, UTC), `site.key` (from `DOS_LEADS_SITE`),
  and to `consent`: `agreed_at`, `form_url` (the page the request came from) and `ip_hash`
  (an HMAC of the visitor's IP with a site salt, never the IP).
- **Attribution in 0.1.0** is only what the request itself carries: the page URL and the referrer.
  No tracking cookie, so nothing new needs a cookie notice. Landing page and UTM fields can come
  later with DoS Accounts or a consented cookie.
- **Event types** accepted in 0.1.0: the full table from the architecture plan, so later phases
  don't need a DoS Leads release. Only `seller.agent_request` is sent by anything yet.
- **Callers stay safe without it.** Every call is wrapped in `function_exists( 'dos_lead' )`, so
  a site without DoS Leads keeps working exactly as it does today.

## The outbox

Table `{prefix}dos_lead_outbox`:

| Column | Notes |
|---|---|
| `id` | bigint, primary key |
| `event_id` | char(36), **unique**: queuing the same lead twice does nothing |
| `type` | the event type, for the admin list |
| `body` | the envelope JSON exactly as it will be sent; **cleared once sent** |
| `status` | `pending`, `sending`, `sent` or `failed` |
| `attempts`, `next_attempt_at` | retry schedule |
| `claim_token`, `claimed_until` | the atomic claim (below) |
| `last_code`, `last_reason` | the intake's last reply, for the admin list |
| `created_at`, `sent_at` | |

- **The body is fixed at queue time** and every retry sends those same bytes with a fresh
  signature, so the signature always covers exactly what the intake receives.
- **Claiming:** a sender takes a row with one `UPDATE … WHERE id = ? AND (status = 'pending' AND
  next_attempt_at <= NOW() OR status = 'sending' AND claimed_until < NOW())`, setting its own
  claim token and a 60-second hold, and only sends if that update changed one row. Two workers can
  never send one row at the same time, and a worker that dies mid-send frees its row after a minute.
- **No lead data left behind:** a sent row's body is set to NULL at once; the row (type, times,
  status, no personal data) is deleted after 30 days by a daily job. A failed row keeps its body
  for 30 days so it can be resent, then is deleted too.

## Sending

**Right away.** After queuing, the plugin sends at `shutdown`, after the page response has been
handed back (`fastcgi_finish_request()` or `litespeed_finish_request()`, whichever the server has).
If neither exists, it does not send inline, so the visitor never waits; the 5-minute job sends it.

**The request** follows the intake contract: `POST`, `Content-Type: application/json`, header
`X-DoS-Signature: t=<unix time>,v1=<hex HMAC-SHA256 of "t.body" keyed with DOS_LEADS_KEY>`,
20-second timeout, no redirects followed.

**The reply** decides what happens next:

| Reply | Outbox does |
|---|---|
| 200 (stored or duplicate) | `sent`, body cleared |
| 400, 413 | `failed` at once: retrying the same bytes can't help |
| 401 | retry on the schedule (a key or clock problem may get fixed); `failed` after the last try |
| 503, other 5xx, timeout, no answer | retry on the schedule |

**Schedule:** 5 minutes, 15 minutes, 1 hour, 3 hours, 6 hours, 12 hours after the first try,
then `failed` (about 22 hours in all).

**Failed leads:** an admin notice on every admin page until the row is resent or deleted, and one
email per day to the site's admin address saying how many leads failed, with a link to the page.
The email carries no lead details.

## Cron

Retries need a real cron: WP-Cron only runs when someone loads an uncached page.

- Each site gets a server cron (Hostinger's cron jobs) calling `wp-cron.php` every 5 minutes, and
  `DISABLE_WP_CRON` set to `true` in `wp-config.php`.
- DoS Leads registers a 5-minute schedule and a daily cleanup.
- It records when its 5-minute job last ran. If that is over 15 minutes ago, the admin page and an
  admin notice say the cron isn't running.

## Admin page (DoS Tools → DoS Leads)

Uses the Toolkit's `DOS_Admin::add_plugin_page()` when the Toolkit is active, Settings otherwise.
Administrators only.

- **Status:** the three constants (set, well-formed; the key's presence only), the last cron run,
  and counts of pending, failed and sent in the last 30 days.
- **Pending and failed leads:** type, queued time, attempts, last reply. The email shows masked
  (`p***@example.com`). **Resend** puts a row back to pending now; **Delete** removes it.
  Both are nonce-checked.
- No setting is stored in the database in 0.1.0.

## FSBO Core 0.39.0

In `class-agent-requests.php`, right after the request is recorded and before the email:

- If `dos_lead()` exists, call it with type `seller.agent_request` and the request's own UUID as
  `event_id`, so FSBO's 15-minute retry can never create a second lead.
- **person:** the seller's email, display name and the phone they entered.
- **consent:** `share_with_agent` true and `contact_by_phone` true (they asked for a call and gave
  a best time); `contact_by_text` and `marketing_email` false; the exact consent text shown, as
  `fsbo-agent-1`.
- **context:** listing ID (not its URL: FSBO listing URLs are built from the street address, so
  no street address reaches the ledger or backups), city and state, asking price, listing status, days live, views in the
  last 7 days, showings and offer count, best time to call, the seller's note to the agent, and
  FSBO's request id. Never the seller's private activity notes or message bodies.
- The email to the agent and the existing optional webhook stay exactly as they are for the
  week in parallel.

## Tests (stubbed WordPress, run on every release)

- Envelope: required fields, email lowercased and trimmed, unknown type refused, 64 KB limit,
  the plugin's fields added, no IP stored.
- Signature: a fixed vector that the intake's Postgres check must also accept.
  Key `0123456789abcdef0123456789abcdef`, `t=1700000000`, body
  `{"schema":"dos.lead/1","site":{"key":"test"}}` →
  `v1=d59d2bd55754cdbe173a98cec90bbf2ea43334050754c1c0c324d59cb1c5145d`.
- Outbox: a second queue of the same `event_id` adds nothing; a claimed row can't be claimed
  again until its hold passes; each reply code leads to the right state; the body is cleared on
  `sent`; the schedule's times.
- Cleanup: rows over 30 days are deleted; failed rows keep their body until then.
- FSBO: with DoS Leads absent nothing changes; with it present one lead is queued with the
  request's UUID, and a retry of the request queues nothing new.
- The updater copy matches `shared/` (the existing `test-shared-copies.php`).

## Order and approvals

1. Build DoS Leads 0.1.0 and FSBO Core 0.39.0 on a branch, with tests. Open a pull request.
2. Before merging, one live check: a scratch script signs and sends a test lead using a new
   `test` key, to prove PHP's signature matches the intake's. Then the key is retired.
3. **The owner merges and tags** `dos-leads-v0.1.0` and `dos-fsbo-core-v0.39.0`. Releasing
   changes no site until the plugins are installed and updated.
4. **First FSBO market, with the owner's go-ahead:**
   1. The owner makes the site's key in Neon and adds the three constants to `wp-config.php`.
   2. Server cron set up, `DISABLE_WP_CRON` on.
   3. DoS Leads installed, FSBO Core updated.
   4. One agent request sent from a test seller account. It should arrive both by email and in
      the ledger.
5. **A week in parallel:** each FSBO agent-request email should have a matching ledger row. The
   test seller rows are removed from the ledger at the end.
6. The other FSBO markets follow the same steps, one at a time.

## Choices made

- **FSBO consent mapping:** the current wording ("a licensed real estate agent who may contact
  me") is read as sharing plus phone contact, not texting or marketing, pending the legal review
  (open decision 9) and the wording fix for an affiliated team (open decision 8).
- **Failed-lead email:** a daily count with a link, no lead details.
- **Attribution:** request URL and referrer only in 0.1.0; no cookie.
- **Site keys for FSBO:** one per market site, `fsbo-<market>`.
