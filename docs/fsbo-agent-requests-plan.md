# FSBO agent requests: always available, plus market prompts (FSBO Core 0.40.0)

Status: **approved 2026-12-21 with the recommended choices** (1a: "came off the market"; every status but sold; market prompts on drafts and listings in review, dashboard only).

## What changes for a seller

1. **Always available.** A seller can ask to talk to an agent at any point, not just once the
   listing is live: while it's a draft, in review, awaiting payment, live, under contract, paused,
   expired or sent back for changes. Only a **sold** listing doesn't offer it.
2. **The 30-day prompt stays.** After 30 days live with no open offer, the "Want a second
   opinion?" card still shows on the overview, as it does today.
3. **New: market prompts.** When the weekly competition check finds that a home like the seller's
   has **just come on the market**, or that one has **left the market**, the seller gets a short
   prompt offering an agent. It shows on the dashboard and in the weekly competition email.

Same rules as today for every request: the seller ticks the consent box, one request per listing
every 30 days, at most 10 a day per seller, and the email plus the ledger copy (no Follow Up Boss,
no outside CRM).

## 1. Always available

| Where | Today | 0.40.0 |
|---|---|---|
| "Get help from a listing agent" link under each listing in **My listings** | Live and under contract only, and only when the activity panel shows | Every status but sold; shown for every listing row, not inside the activity panel |
| The same link in **Seller resources** | Live and under contract only | Every status but sold |
| The server check on the request | Live and under contract only (409 otherwise) | Every status but sold |
| The 30-day card on the **Overview** | Live, 30+ days, no open offer, not snoozed or dismissed | No change |

**The email to the agent recipient** handles a listing that isn't live:

- The status line says what it is, for example "Status: Draft (not live yet)", instead of a
  days-live count. (This also fixes the "20808 days live" seen in the test email.)
- Fields the seller hasn't filled in yet (price, address, headline) are left out, not printed blank.
- The listing link is only included once the listing has a public page.
- A new line says **what led to the request**: "Asked from the dashboard", "30-day prompt",
  "New home like theirs on the market" or "Home like theirs left the market".

**The ledger copy** gets the same two facts in `context`: `listing_status` and `trigger`
(`link`, `card_30_day`, `market_new`, `market_gone`). That lets you count which prompts bring
requests. Still no street address and no listing URL in the ledger.

## 2. Market prompts

**Where the events come from.** The weekly competition check already runs for every listing that
is live or not yet listed (draft, in review, awaiting payment) and has a ZIP. It keeps each home
for sale in that ZIP and notes:

- **New:** a home first seen this week (not part of the ZIP's first check), and similar to the
  seller's (same kind of home, beds within one, size within 30%).
- **Left the market:** a similar home that was for sale last week and isn't this week.

**What the seller sees.**

- **Dashboard card** (overview, above the to-do list), one per listing, replacing the previous
  week's:
  - New: "A home like yours just came on the market in 91803: 3 bd · 2 ba · 1,450 sq ft at
    $899,000. Want an agent's take on your price?" **[Talk to an agent] [Not now]**
  - Left the market: "A home like yours in 91803 just came off the market. Want an agent's take on
    where that leaves you?" Same buttons.
  - If both happened, one card mentions both.
- **Weekly competition email:** when the week has a new or departed similar home, the email adds
  one short line and a "Talk to an agent" button that opens the dashboard with the form ready.
  This only goes to sellers who have that email on (on by default once live, off before, as today).

**Limits, so it doesn't nag.**

- At most one market prompt per listing per week (it rides on the weekly check).
- "Not now" hides that week's card. "Don't show again" (from the 30-day card) also stops market
  prompts for that listing.
- No market prompts within 30 days of a request the seller already sent, or while the listing has
  an open offer.
- Facts only, as the competition panel already does: no street address, photo or link for the
  other home.

## Decisions for you

1. **"Sold" vs "left the market."** The weekly check only sees homes *for sale*, so when one
   disappears it can't tell sold from pending or withdrawn. Options:
   - **(a) Recommended for now:** say "came off the market". Uses the data already collected; no
     n8n change.
   - (b) Later: extend the weekly n8n workflow to look up each departed home's status and say
     "sold" or "went pending" when it's known. More lookups each week, and a workflow change.
2. **Which statuses get the link.** Recommended: every status but sold. Alternative: also hide it
   for "sent back for changes" (rejected) listings.
3. **Market prompts before a listing is live.** Recommended: yes for drafts and listings in review,
   since the competition check already watches them and a hesitant seller is the one most likely
   to want an agent. Dashboard only, since the weekly email is off before listing unless the seller
   turned it on.

## Build and test

- **FSBO Core 0.40.0** only. No change to DoS Leads, the n8n intake, the ledger or the weekly
  competition workflow (with decision 1a).
- Files: `class-agent-requests.php` (status check, email, trigger), `class-competition.php`
  (market events per listing, email line), `class-repository.php` (owner view), `assets/dashboard.js`
  (link placement, market card), CSS for the card.
- Tests: agent requests from each status (sold refused); email with missing fields; trigger in the
  email and the ledger copy; market events (new, gone, both, baseline week ignored, not similar
  ignored); the weekly limit, "Not now", "Don't show again", the 30-day quiet period and open-offer
  suppression; the email line only when the seller's email is on. The full suite must pass.
- Release through the usual tag and workflow.

## Rollout on Los Angeles

1. Install 0.40.0. Auto-update is off there, so this needs SSH turned on for a few minutes, or an
   upload in WP Admin.
2. Test as a test seller with a **draft** listing: the link shows, the request sends, the email
   says "Draft (not live yet)" and names the trigger, and the ledger row has `listing_status` and
   `trigger`. The email goes to the agent recipient, as before.
3. Test a market prompt with one staged competition week for the test listing's ZIP, then remove
   the staged rows, the test seller and the test listing, and delete the ledger row.
4. Turn SSH back off.

## 0.41.0: the agent button everywhere

Approved placement. The 0.40.0 text link is replaced by a filled "Talk to an agent" button; the
server rules are unchanged.

- **My listings rows:** to the right of the listing details; below them, full width, on narrow screens.
- **Every dashboard banner:** Overview, My listings, Inbox, Seller resources, Paperwork, Pros to line
  up and Real estate news. With several eligible listings the form asks which one.
- **Listing editor:** in the top bar next to "My listings" on each step, for the listing being
  edited. The step is saved first; if that fails, the error shows under the top bar with a
  "Talk to an agent without saving" link that keeps what's typed. A brand-new listing that hasn't been saved yet has no button.
- **After a request:** for 30 days a note ("Agent request sent {date}. An agent will reach out.")
  takes the button's place: per listing on a row and in the editor; on a banner only when no listing
  can be asked about.
- **Hidden** when the seller has no listings or only sold ones.

The 30-day card and the market card are unchanged.

0.41.2: on My listings the banner leaves the button out, since every listing row has its own right below it. Every other page keeps the banner button.

## 0.42.0: asking before a listing exists

0.42.1: the no-listing email and webhook include the typed address; the ledger still never gets a street.

A seller can ask for an agent with no listing to ask about: none yet, or only sold ones.

- **Where:** the top bar of step 1 of a new, unsaved listing (pressing it saves nothing), the Overview
  banner, and the empty state on My listings. Other banners are unchanged.
- **Route:** `POST fsbo/v1/my/agent-request` with consent, phone, best time, note, trigger and
  optional street, unit, city, state and 5-digit ZIP (street and unit since 0.42.1). Refused with 409
  while the seller has a listing that isn't sold, so requests stay listing-based from then on.
- **Stored** in user meta `_fsbo_agent_seller_requests` (last 10), with its own retry hook
  `fsbo_agent_seller_request_retry`. DoS Leads retries its own queue.
- **Limits:** the same 10 a day per seller, and one such request every 30 days. Within those 30 days
  it also counts as the latest request for each of the seller's listings, so no card, market prompt
  or second request follows from a listing added afterwards. Requests made about a listing don't
  count against this one.
- **Guards:** 3 a day per connection (hashed IP) on this route; a lock meta (`_fsbo_agent_lock`, stale
  after 60 seconds) against double submits on both routes; admins and moderators are refused (403) and
  see no button; the trigger is always `link`. A listing route refusal caused by one of these requests
  says "You already asked for an agent on {date}."
- **Review page:** these requests show in a seller's listing's agent box and in a list of the latest
  ten, with whether the email went. A retry whose email still fails logs the request ID.
- **Delivery:** the same email address, webhook and lead queue. The email says "Status: No active listing"; the lead and webhook have `listing_status: none` and no listing fields.
- **List response:** `GET my/listings` also returns `agent` (`can_request`, `last_request_ts`,
  `limited`).

## 0.43.0: the market summary, the day-30 email and recent sales

### The summary

`Competition::market_summary()` puts together the weekly ZIP check and recent sales, only from data
that exists, and returns nothing when there is neither. It is shown on the 30-day card
(`agent.summary` in `my/listings`, only while the card shows), in the day-30 email, and in the agent's
email for requests with the trigger `card_30_day` or `email_30_day` (`market` in the webhook). The
lead ledger gets none of it.

- **Like yours:** the same kind of home, beds within one, size within 30%. With fewer than 3 such
  homes the numbers cover the whole ZIP and say so. Sales are judged the same way, separately.
- **For sale:** only when the ZIP's newest weekly check is at most 10 days old.
- **A month ago:** counted from the stored homes, the same way as today's number (same homes, the
  seller's own left out): first seen at least 28 days ago and not gone by then. Shown once the ZIP has
  been checked for 28 days.
- **Recent sales:** the last 30 days, only when the ZIP's sold check is at most 10 days old. With sales
  only, the heading is "The market in {zip}".

### The email

Sent by the daily job to the seller, once per listing (`_fsbo_agent_30_mail`, set even if sending
fails), when the card applies (live, no open offer, no request in the last 30 days, not snoozed or
dismissed), the listing is 30 to 36 days live (the nudge days setting, plus 6), it has a 5-digit ZIP
and market emails are on for it (the same switch as the weekly email). The footer carries the mailing
address setting when set; the subject names the ZIP only when there is a summary. Off when agent requests are off. Its button opens
`?fsbo_agent=email_30_day&fsbo_for={listing}` on the dashboard, which survives signing in. If the listing can't take a request, the dashboard says so.

### Turning market emails off from the email

The day-30 email and the weekly competition email link to
`{site}/?fsbo_market=off&l={listing}&t={token}` and send it as `List-Unsubscribe` with
`List-Unsubscribe-Post: List-Unsubscribe=One-Click`. The token is an HMAC-SHA256 of
`market-off|{listing}` under a key derived from the site salt; nothing is stored, it does not expire,
and the URL holds nothing about the seller. A GET only shows a confirmation page. A POST sets
`_fsbo_comp_email` to `off`, as the dashboard switch does; repeating it changes nothing. Bad links get
a 403 page and are limited to 30 an hour from one connection; good links are never limited, since mail
apps post from shared addresses.

### Sold homes

Table `{prefix}fsbo_zip_sold`: zpid, ZIP, type, beds, baths, size, sold price, sold date, days on
market, first and last seen. No street, address, photo, link, location, agent or broker. Rows are
deleted 120 days after the sale date.

### Route: `POST fsbo/v1/competition/sold`

Same permission as `competition/rows`.

```json
{ "zip": "90012", "complete": true, "rows": [
  { "zpid": "123", "ptype": "single_family", "beds": 3, "baths": 2, "sqft": 1500,
    "price": 750000, "soldDate": "2026-12-01", "daysOnMarket": 24 } ] }
```

- `soldDate` starts `Y-m-d` (a date-time is fine), not in the future (UTC) and at most 120 days old; otherwise the row is
  skipped. `zpid` and `price` follow `competition/rows`. `daysOnMarket` is 0 to 3650, else unknown.
- At most 500 rows are read; the rest count as skipped. A zpid already on file is updated (ZIP,
  type, beds, baths, size, price, sold date, days on market, last seen).
- `complete: true` records the ZIP as checked (option `fsbo_sold_checked`, entries kept 60 days),
  unless 500 or more rows were posted, or rows were posted and none were saved.
- Response: `{ zip, complete, added, updated, skipped }`; `complete` is true only when recorded.

## 0.43.1: three market-check emails, and a new layout

- **Steps:** the nudge days setting, then 15 and 30 days later (30, 45 and 60 by default). A step is
  due while the listing is that many to 6 more days live. A missed step is never sent later, and a
  listing gets at most one of these emails a day.
- **Once each:** `_fsbo_agent_30_mail` for the first step (as in 0.43.0, so those listings don't get it
  again), `_fsbo_agent_mail_{day}` for the later ones, set even if sending fails. Uninstall removes both.
- **Who:** as for the day-30 email, at every step. "Not now" snoozes 30 days, so on day 30 it skips the
  day-45 email.
- **Same email:** the headline and subject name the step; the text names the days live. The button's
  trigger is `email_{day}_day` for the configured steps (`email_30_day` is always accepted). The agent
  email says "{day}-day email" and has the market block; the ledger copy gets the trigger only.
- **Layout:** the HTML version is tables with inline styles, no images, with a hidden preview line. A
  header, the listing's days, views and showings, the market tiles, recent sales, the agent panel and
  the footer. With no market data the market parts are left out.

