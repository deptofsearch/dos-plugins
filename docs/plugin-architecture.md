# DoS plugin architecture: consolidation and standards

Status: **all five decisions made by Ryan on 2026-12-15** (see the end).
Nothing has been built, merged, deleted or deactivated yet. Each phase that
changes a live site still gets its own go-ahead before it ships.

Covers both plugin repositories: `deptofsearch/dos-plugins` (13 plugins, 3
themes) and `deptofsearch/openhousesin-plugins` (OHI Core, Accounts, Homes,
and the retired OHI City Search).

## The goal

Every plugin is one of three kinds, and the kind decides where it lives, what
it may contain and what it may depend on.

| Tier | What it is | Rule | Plugins |
|---|---|---|---|
| **1. Platform** | Installed on every site | No site names, no content. Everything ships off until a box is ticked. | **DoS Toolkit** (SEO, AI Search, Images, Links, Redirects, Utilities), the shared GitHub updater |
| **2. Shared features** | Installed on any site that needs the feature | Configured per site, styled from shared tokens, no brand strings | **DoS City Search**, **DoS Market Images** (generalize), **DoS Accounts** (new, extracted), **DoS SAAB Gallery** (generalize later as DoS Gallery), **DoS Tables** (roadmap) |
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
going into DoS Market Images 1.7.0 (PR #95, `includes/styles.php` and
`assets/revnm-styles.css`, already setting the `--dos-*` tokens below), SAAB's
is a child theme, and City Search already reads a `--dos-cs-accent` variable.

Carrying a site's brand inside its site plugin works for Agents, which only
BREANM runs. It clashes with item 9: if Market Images becomes a shared plugin,
REVNM's colours would ship to every site that installs it. So either the
layer moves out to `dos-revnm-styles` when Market Images is generalized (two
files, per the styles thread), or Market Images stays REVNM-only.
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

Phases 1 and 2 are safe to start now: they add hooks and stand-downs and
change nothing on a site until a module is switched on.

## Decisions (made 2026-12-15)

1. **DoS Accounts:** build one shared accounts plugin that the REVNM
   dashboard, OHI planner and FSBO all use? **Ryan: yes (2026-12-15).** Not
   built yet.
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
   the shared `--dos-*` tokens (2026-12-15).** REVNM's layer moves out of
   Market Images into `dos-revnm-styles`; BREANM's moves out of Agents later.
