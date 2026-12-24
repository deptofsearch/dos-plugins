# DoS plugin architecture: consolidation and standards

Status: **all five decisions made by Ryan on 2026-12-15** (see the end).
Nothing has been built, merged, deleted or deactivated yet. Each phase that
changes a live site still gets its own go-ahead before it ships.

Item 11 (leads) was added on 2026-12-21. Its decisions are open; see
"Open decisions" at the end.

Covers both plugin repositories: `deptofsearch/dos-plugins` (13 plugins, 3
themes) and `deptofsearch/openhousesin-plugins` (OHI Core, Accounts, Homes,
and the retired OHI City Search).

## The goal

Every plugin is one of three kinds, and the kind decides where it lives, what
it may contain and what it may depend on.

| Tier | What it is | Rule | Plugins |
|---|---|---|---|
| **1. Platform** | Installed on every site | No site names, no content. Everything ships off until a box is ticked. | **DoS Toolkit** (SEO, AI Search, Images, Links, Redirects, Utilities), the shared GitHub updater |
| **2. Shared features** | Installed on any site that needs the feature | Configured per site, styled from shared tokens, no brand strings | **DoS City Search**, **DoS Market Images** (generalize), **DoS Accounts** (new, extracted), **DoS Leads** (new, item 11), **DoS SAAB Gallery** (generalize later as DoS Gallery), **DoS Tables** (roadmap) |
| **3. Site plugins** | One site's data model and pages | May hold a site's post types, REST routes and templates. Hands SEO, images, accounts and styling to tiers 1–2 instead of building its own. | Agents (BREANM), Best Lenders, Outdoor Seating, Works, Tax Votes (EOA), the SAAB plugins, FSBO Core, OHI Core and Homes, plus one **styles plugin per site** (`dos-<site>-styles`) |

"Work in concert" means a tier 3 plugin never prints its own `<title>`, meta
description, canonical, Open Graph or schema when the Toolkit SEO module is
on, never ships its own image handling, and never builds its own sign-in.

## What I found

### 1. Six plugins print their own SEO head, and three of them ignore the Toolkit

| Plugin | Prints its own head tags | Stands down for Toolkit SEO? |
|---|---|---|
| DoS Agents | titles, OG, meta | yes (`DOS_Toolkit::is_active`) |
| DoS Best Lenders | titles, OG | yes |
| DoS Outdoor Seating | titles, schema | yes, and seeds Toolkit meta (the right pattern) |
| DoS SAAB Toolkit | titles, OG, canonical, schema, sitemap | **no**: checks Yoast, Rank Math and SEOPress only (not AIOSEO, not the Toolkit) |
| DoS SAAB Gallery | title parts, schema | **no** |
| DoS FSBO Core | schema, sitemap | **no** |

Turning the Toolkit SEO module on at shotandabeer.com today would print two
canonicals and two OG sets. **Fix:** the Toolkit SEO module gets a small
contributor API, and site plugins hand it data instead of printing:

- filters `dos_seo_title`, `dos_seo_description`, `dos_seo_canonical`,
  `dos_seo_og_image`, `dos_seo_schema_nodes` (add a node to the one graph);
- one helper, `dos_seo_owner()`, that returns `toolkit`, `yoast`, `aioseo`,
  `rankmath`, `seopress`, `tsf` or `plugin`, so every plugin asks the same
  question the same way instead of keeping its own list of SEO plugins.

Outdoor Seating already works this way (it seeds `_dos_seo_title`), so it is
the model to copy.

### 2. DoS SAAB Toolkit still ships the SEO and Images code the Toolkit absorbed

`class-saab-images.php` differs from `legacy/saab-toolkit` by 4 lines, and the
SEO class is the same port. The Toolkit's `seo` and `images` modules replaced
both. What is unique to SAAB Toolkit is the restaurant pages, dish board,
Best Of hubs, restaurant browse and their sitemap.

**Fix:** after a parity check on shotandabeer.com (view source on a review, a
restaurant page, the homepage), turn on Toolkit SEO and Images there and
remove SEO and Images from SAAB Toolkit in its next release.

### 3. shotandabeer.com runs four DoS plugins plus a child theme

SAAB Home (homepage search), SAAB Toolkit (restaurants), SAAB Food Trucks (one
shortcode) and SAAB Gallery. Home, Toolkit and Food Trucks all read the same
review taxonomies and data.

**Fix:** fold Home and Food Trucks into one site plugin, **DoS SAAB**, with
the restaurant code from SAAB Toolkit, using the Toolkit's `DOS_Module`
on/off pattern so each part can still be switched off alone. Gallery stays
its own plugin because nothing in it is SAAB-specific beyond the name; it
becomes **DoS Gallery** whenever a second site wants galleries.

### 4. Two sites built their own accounts, and REVNM is about to build a third

FSBO Core and OHI Accounts each have their own security guards (client IP,
rate limits, honeypot, Cloudflare Turnstile — the file comments are word for
word the same), mailer, visitor role and lifecycle, a cache-safe "Sign In"
header item driven by a cookie, saved items and account deletion. FSBO signs
in with a password, OHI with an emailed 6-digit code. The REVNM
registered-user dashboard needs all of the same.

**Fix:** extract **DoS Accounts** (tier 2):

- sign-in by emailed code (OHI's flow) or password (FSBO's), chosen per site;
- the security guards, mailer and privacy export/erase in one place;
- the header "Sign In / My …" item, page-cache safe;
- a dashboard shell with tabs that other plugins register
  (`dos_accounts_register_tab`), a saved-items store any plugin can use, and
  one REST namespace, `dos-accounts/v1`;
- a member role with only `read`;
- a mailer that also sends recurring digests with RFC 8058 one-click
  unsubscribe;
- account deletion that fires `dos_accounts_delete_user` so each tab removes
  its own data (follows, saved home, mail log).

The REVNM dashboard spec (`deptofsearch/Claude` PR #218,
`realestatevaluesnearme/docs/user-dashboard-spec-2026-12-15.md`) already
assumes this: its tabs would be My cities, My home, Email settings and an
admin demand report.

Then FSBO's seller dashboard, the OHI planner and the REVNM dashboard become
tabs on it. Build it first for REVNM (new, nothing to migrate), then move OHI,
then FSBO, each behind a migration that keeps existing users and their saved
items.

### 5. Two updaters

`dos-plugins` vendors one `DOS_GitHub_Updater` into 12 plugins, and
`tests/test-shared-copies.php` keeps the copies identical. OHI Core carries a
different updater (it serves all OHI plugins from a private repository and
needs a token). **Fix:** give the shared updater the OHI features it lacks
(a `repo` argument and "serve sibling plugins"), then OHI Core vendors the
shared copy like everyone else. The OHI repository can stay private.

### 6. Leftovers from the city search merge

`dos-ohi-city-search` is retired (both OHI sites moved to DoS City Search
2.0.0 on 2026-10-07) but is still in `openhousesin-plugins/plugins/` and in
`dos-plugins/legacy/`. Keep the `legacy/` copy as the reference and delete
the one in `openhousesin-plugins`.

### 7. Admin screens are in five places

Tools (City Search, Market Images, Outdoor Seating), Settings (SAAB Gallery,
SAAB Home, SAAB Toolkit, Best Lenders, FSBO) and the Toolkit's own DoS Tools
menu. **Standard:** every DoS plugin adds its screen under **DoS Tools** when
the Toolkit is active and falls back to Settings when it is not. One helper in
the Toolkit (`DOS_Admin::add_plugin_page()`) does the choosing.

### 8. Every site styles itself differently

BREANM's brand layer is inside DoS Agents (`breanm-brand.css`), REVNM's is
DoS REVNM Styles 0.1.0 (`plugins/dos-revnm-styles`, PR #95, already setting
the `--dos-*` tokens below), SAAB's is a child theme, and City Search already
reads a `--dos-cs-accent` variable. Keeping brand layers out of shared plugins
is what lets Market Images (item 9) be shared.
**Standard:**

- one styles plugin per site, `dos-<site>-styles` (BREANM's layer moves out
  of Agents into `dos-breanm-styles`);
- each sets a shared token set that tier 2 plugins read:
  `--dos-accent`, `--dos-accent-tint`, `--dos-on-accent`, `--dos-ink`,
  `--dos-muted`, `--dos-border`, `--dos-paper`, `--dos-surface`,
  `--dos-font`, `--dos-font-display`, `--dos-radius`;
- site-only tokens keep the site prefix (`--revnm-buyer`, `--breanm-graphite`).

That is what lets City Search, Accounts and Market Images look native on
every site without a per-site build.

### 9. Market Images is REVNM-only today, but nothing about it needs to be

The WPA poster images, palettes and carousels would serve OHI, FSBO and
BREANM city pages too. **Fix:** move the palettes and the `revnm/v1` palette
route into `dos-market-images/v1` with a per-site palette set, keeping
`revnm/v1` as an alias so the n8n workflows don't break.

### 10. Naming

Plugin names mix "DoS - City Search", "DoS City Search" and "DoS SAAB
Toolkit". **Standard:** `DoS <Name>` with no dash, slug `dos-<name>`, text
domain = slug, tag `<slug>-v<version>`, a CHANGELOG per plugin, tests at
`tests/test-<slug>-*.php`. REST namespaces stay as they are, since n8n
depends on them.

### 11. Leads leave each site in a different way, or not at all

Department of Search sites are meant to generate leads. Today:

| Site | Where a lead goes |
|---|---|
| For Sale By Owner In | "Talk to a listing agent" requests: an email plus an optional JSON webhook, signed with HMAC-SHA256 and retried once. The contact form and new-listing alert sign-ups: email or WordPress only. |
| Open Houses In | Planner accounts, saved open houses and buying-journey stages stay in WordPress user meta. Nothing leaves the site. |
| Real Estate Values Near Me | No capture at all, though its home-value pages carry the strongest seller intent. |

No site keeps its leads anywhere shared, so nobody can see one person across
sites or compare sites by lead volume. FSBO's signing key is derived from
`wp_salt( 'auth' )`, so rotating WordPress salts silently breaks its
webhook.

**Fix:** a tier 2 plugin, **DoS Leads**, installed on every site that
captures leads, plus one intake workflow in n8n and a lead ledger the
business owns.

> **Standing rule (2026-12-21): no Follow Up Boss, and no outside CRM.** No
> DoS site (For Sale By Owner In, Open Houses In, Real Estate Values Near Me,
> or any new one) is ever connected to Follow Up Boss: not from the site, not
> through n8n, not through the ledger. The ledger is the CRM. Leads are worked
> from the site's email and the ledger, by hand. Don't plan, build or suggest
> a connection to Follow Up Boss for these sites.

```
site plugin ──dos_lead()──> DoS Leads ──signed JSON──> n8n "DoS - Lead Intake"
                             (outbox)                   verify → ledger → reply
                                                                  │
                                                         lead ledger (every lead;
                                                         nothing leaves it)
```

**What a site calls.** One function, guarded so a site keeps working (and
falls back to its email) when DoS Leads isn't installed:

```php
if ( function_exists( 'dos_lead' ) ) {
    dos_lead( 'seller.agent_request', array(
        'person'  => array( 'email' => $email, 'name' => $name, 'phone' => $phone ),
        'consent' => array( 'share_with_agent' => true, 'contact_by_phone' => true, 'text' => $consent_text ),
        'context' => array( 'listing_url' => $url ),
    ) );
}
```

DoS Accounts calls it too (for example `*.account_created`), so a site with
accounts gets lead events without its own code.

**The event (`dos.lead/1`).** One JSON envelope: `event_id` (a UUID made
once and reused on every retry), `type`, `occurred_at`, `site` (`key` from
config, never the domain), `person`, `consent`, `intent`, a per-type
`context`, and `attribution` (landing URL, referrer, UTM fields).

- **Consent per channel:** `share_with_agent`, `contact_by_phone`,
  `contact_by_text`, `marketing_email`, with the exact words agreed to, the
  wording's version, the time, the form URL and a hash of the IP. Whoever
  texts or calls a lead checks its flag first. A lead without
  `share_with_agent` is stored but never passed to an agent.
- **Never sent:** private seller notes, buyer–seller message bodies,
  passwords, sign-in codes.
- **The contract** is the event-type table in `docs/leads.md` (to be
  written with the plugin). A new type goes there first.

| Type | Site |
|---|---|
| `seller.agent_request`, `seller.account_created`, `seller.listing_live` | For Sale By Owner In |
| `buyer.account_created`, `buyer.message_sent` (no body), `alerts.subscribed` (after double opt-in) | For Sale By Owner In |
| `visitor.account_created`, `visitor.saved_open_house` (1st and 3rd save), `visitor.journey_stage` | Open Houses In |
| `valuation.requested` | Real Estate Values Near Me (new form) |
| `contact.message`, `person.unsubscribed`, `person.erased` | Every site |

**Delivery.**

- **Send right away.** `dos_lead()` writes an outbox row and sends after the
  page response is flushed, so most leads arrive in seconds.
- **Outbox as the fallback.** Table `{prefix}dos_lead_outbox`, with
  `event_id` unique and rows claimed atomically so two workers never send
  one twice. Retries back off over about a day, then the row is marked
  failed with an admin notice and an email copy.
- **Retries need real cron.** WP-Cron can't be relied on (cached pages
  never trigger it), so every site gets a server cron calling `wp-cron.php`
  every 5 minutes.
- **No lead data left behind.** A sent row's body is cleared at once and
  the row is deleted after 30 days. Tools → DoS Leads lists pending and
  failed rows with resend.
- **Signing:** header `X-DoS-Signature: t=<unix time>,v1=<HMAC-SHA256 of
  "t.body">`, re-signed on every attempt. The intake rejects anything more
  than 5 minutes old.
- **Configuration:** one random key per site, plus the intake URL and site
  key, set as `DOS_LEADS_KEY`, `DOS_LEADS_URL` and `DOS_LEADS_SITE` in
  `wp-config.php`, never in this repository.

**The intake (n8n).**

1. Read the raw body (HMAC over re-encoded JSON won't match), then verify
   the key, timestamp and signature.
2. Write to the ledger through `Ledger - Write`:
   `INSERT … ON CONFLICT (event_id) DO NOTHING`.
3. **Reply 200 only after the insert succeeds**, so a site never marks a
   lead sent before it's stored.
4. Nothing else. The intake never sends a lead anywhere but the ledger.
   Each site still emails its own notice as before, and that email is what
   someone works from. `route_status` in the schema is unused and stays
   `pending`.

**The ledger.** Postgres on Neon's free plan (decision 7), moving to a paid
Neon plan when it outgrows it. Upgrading is a billing change, not a data
migration. Two tables: `people` (one row per email, sites seen on,
unsubscribe flags) and `lead_events` (every envelope, raw, `event_id`
unique). A per-site export is one query, which keeps each site separable
if one is ever sold.

- **Every ledger write goes through one n8n sub-workflow, `Ledger - Write`,**
  so changing where the ledger lives later means replacing that one piece.
- **The free plan allows 1 GB per project** and suspends compute after 5 idle
  minutes. The first write after a quiet spell takes a moment longer; the
  intake waits for it, and a failed write is answered as a failure so the
  site keeps the lead and retries.
- **Backups:** the free plan's restore window is short, so a nightly n8n job
  exports both tables to private storage. Restoring from that export gets
  tested once before phase 10.
- **Never an n8n data table** (it lives inside n8n's own database, which is
  near its size cap) **and never a free tier that pauses for inactivity.**

**Not in scope:** single sign-on across sites (people are matched by email
in the ledger), and building a CRM.

**Before any of this ships:** each site's privacy policy and sign-up
wording must say that details may be shared with an agent. Today only
FSBO's agent request asks, and Open Houses In and the other FSBO forms
don't.

## Order of work

| Phase | Work | Changes a live site? | Needs Ryan |
|---|---|---|---|
| 1 | Toolkit: `dos_seo_owner()`, SEO contributor filters, `DOS_Admin::add_plugin_page()`, shared `--dos-*` tokens doc | No (new API, modules still off) | No |
| 2 | SAAB Toolkit, SAAB Gallery, FSBO Core stand down for Toolkit SEO and use its filters | Only once Toolkit SEO is on | No |
| 3 | DoS Accounts 0.1.0, built for the REVNM dashboard | REVNM only, new feature | Yes: approve DoS Accounts as the dashboard's base |
| 4 | Turn on Toolkit SEO + Images at shotandabeer.com, strip them from SAAB Toolkit | Yes | Yes |
| 5 | Merge SAAB Home + Food Trucks + restaurant code into DoS SAAB | Yes (old plugins switch off) | Yes |
| 6 | OHI planner and FSBO dashboard move onto DoS Accounts, with user migration | Yes | Yes, per site |
| 7 | OHI Core adopts the shared updater; delete retired OHI City Search | OHI sites | Yes |
| 8 | Move BREANM brand layer to `dos-breanm-styles`; generalize Market Images | Yes | Yes |
| 9 | Lead ledger (Neon Postgres behind `Ledger - Write`, nightly export), `DoS - Lead Intake` in n8n, DoS Leads 0.1.0; FSBO agent requests send through it, email kept, a week in parallel | FSBO (release) | Yes |
| 10 | Privacy policy and consent wording per site, then the rest of FSBO's lead events, into the ledger only (no CRM, no Follow Up Boss) | FSBO | Yes |
| 11 | Open Houses In lead events, market by market | OHI sites | Yes, per market |
| 12 | Real Estate Values Near Me `valuation.requested` form | REVNM, new feature | Yes |

Phases 1 and 2 are safe to start now: they add hooks and stand-downs and
change nothing on a site until a module is switched on. Phases 9–12 (leads)
don't depend on 1–8 and can run alongside them once the open decisions
below are made.

## Decisions (made 2026-12-15)

1. **DoS Accounts:** build one shared accounts plugin that the REVNM
   dashboard, OHI planner and FSBO all use? **Ryan: yes (2026-12-15).** 0.1.0
   built 2026-12-24 with the REVNM dashboard (`dos-revnm-members`). It signs
   in by emailed code only; password sign-in waits for the FSBO move (phase 6).
   It sends no `dos_lead()` events: REVNM members are told their details
   aren't shared, so it only fires `dos_accounts_created` for a site to use.
2. **SAAB:** merge SAAB Home, SAAB Food Trucks and SAAB Toolkit's restaurant
   code into one DoS SAAB plugin? **Ryan: yes (2026-12-15).** Not built yet.
3. **OHI repository:** keep `openhousesin-plugins` separate and private with
   the shared updater (recommended), or move OHI into `dos-plugins`, which is
   public? **Ryan: keep separate and private, switch to the shared updater
   (2026-12-15).** Not built yet.
4. **Delete** the retired `dos-ohi-city-search` from `openhousesin-plugins`? **Ryan: yes
   (2026-12-15), after confirming no site still runs it** (`GET ohi/v1/plugins`
   on each OHI site). Not done yet.
5. **Site styles:** one `dos-<site>-styles` plugin per site (recommended, so
   Market Images can be shared), or keep each brand layer inside its site
   plugin as PR #95 does now? **Ryan: one styles plugin per site, filling
   the shared `--dos-*` tokens (2026-12-15).** REVNM's is `dos-revnm-styles`
   (PR #95); BREANM's moves out of Agents later.

## Open decisions (added 2026-12-21, item 11)

6. **Out-of-market leads:** **Decided 2026-12-21: no CRM routing for any
   market.** No DoS site connects to Follow Up Boss or any outside CRM.
   Every lead stays in the ledger and is worked from the site's email.
7. **Ledger database:** **Decided 2026-12-21: Postgres on Neon's free
   plan** from the start, behind the `Ledger - Write` sub-workflow, with a
   nightly export as the backup. Move to a paid Neon plan when it outgrows
   1 GB or needs a longer restore window.
8. **FSBO agent-request wording:** it calls the agent independent of the
   site. **Decided 2026-12-21: it stays that way.** Leads never go to an
   affiliated team's CRM, so the wording doesn't change.
9. **Legal review** of texting (TCPA) and, for the California sites,
   whether CCPA applies, before phase 10's new consent wording goes live.
   **Open.**
