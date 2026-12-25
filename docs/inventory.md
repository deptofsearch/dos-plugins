# Plugin inventory

Status: plugin versions and code homes refreshed **2026-12-21** from `main` of this repository and of `deptofsearch/openhousesin-plugins`. The sections from "Live sites" down are still the **2026-10-01** public-signals pass and are older than this table.

The plan for consolidating these plugins is [`plugin-architecture.md`](plugin-architecture.md). This page is the record of what exists and what is duplicated. Check it before adding a feature to a site plugin.

## DoS source code and where it lives

Every DoS plugin's source is in one of two repositories. Nothing is released from local folders.

| Plugin | Version on `main` | Source | Site(s) |
|---|---|---|---|
| DoS Toolkit | 0.22.2 | `plugins/dos-toolkit` | platform: every site that installs it |
| DoS City Search | 2.3.0 | `plugins/dos-city-search` | Real Estate Values Near Me, every Open Houses In market, For Sale By Owner In |
| DoS Market Images | 1.13.0 | `plugins/dos-market-images` | Real Estate Values Near Me |
| DoS Market News | 0.2.0 | `plugins/dos-market-news` | Real Estate Values Near Me |
| DoS Noindex | 1.1.0 | `plugins/dos-noindex` | Real Estate Values Near Me |
| DoS REVNM Styles | 0.4.1 | `plugins/dos-revnm-styles` | Real Estate Values Near Me |
| DoS For Sale By Owner Core | 0.51.0 | `plugins/dos-fsbo-core` (moved here 2026-12-09) | For Sale By Owner In markets |
| DoS Agents | 0.4.2 | `plugins/dos-agents` | Best Real Estate Agents Near Me |
| DoS Best Lenders | 0.8.2 | `plugins/dos-best-lenders` | Best Lenders Near Me |
| DoS Outdoor Seating | 0.6.21 | `plugins/dos-outdoor-seating` | Outdoor Seating Near Me |
| DoS Works | 0.1.1 | `plugins/dos-works` | departmentofsearch.com |
| DoS SAAB Home | 0.2.1 | `plugins/dos-saab-home` | shotandabeer.com |
| DoS SAAB Toolkit | 0.10.1 | `plugins/dos-saab-toolkit` | shotandabeer.com |
| DoS SAAB Food Trucks | 0.1.3 | `plugins/dos-saab-food-trucks` | shotandabeer.com |
| DoS SAAB Gallery | 0.3.1 | `plugins/dos-saab-gallery` | shotandabeer.com |
| DoS Tax Votes | 0.6.3 | `plugins/dos-tax-votes` | Elected or Appointed |
| DoS Accounts | 0.5.0 | `plugins/dos-accounts` | platform: any site with visitor accounts. First user: Real Estate Values Near Me (live) |
| DoS REVNM Members | 0.17.0 | `plugins/dos-revnm-members` | Real Estate Values Near Me |
| DoS Open Houses In Core | 0.14.0 | `deptofsearch/openhousesin-plugins` (private) | every Open Houses In market |
| DoS Open Houses Accounts | 0.5.3 | `deptofsearch/openhousesin-plugins` (private) | every Open Houses In market |
| DoS Open Houses Homes | 0.1.3 | `deptofsearch/openhousesin-plugins` (private) | every Open Houses In market |
| DoS Department, DoS Magazine Child, DoS SAAB Child (themes) | not released | `themes/` | departmentofsearch.com, shotandabeer.com |
| Retired: DoS Open Houses In City Search | 1.0.0 | `legacy/dos-ohi-city-search` (reference only) | none; replaced by DoS City Search 2.0.0 on 2026-10-07 |

Versions are the plugin header on `main`. What a site actually runs is checked on the site, since sites update themselves through the GitHub updater.

## Shared capabilities by site

A capability built once and reused should be a tier 1 or tier 2 plugin (see [`plugin-architecture.md`](plugin-architecture.md)). **Own copy** means the site plugin has its own version of something another site also built, which is debt to pay down.

| Capability | For Sale By Owner In | Open Houses In | Real Estate Values Near Me |
|---|---|---|---|
| Visitor accounts | own copy (FSBO Core: sellers and buyers) | own copy (OHI Accounts) | shared: DoS Accounts |
| Emailed 6-digit sign-in code | own copy | own copy | shared: DoS Accounts |
| Bot protection (Turnstile, honeypot, rate limit) | own copy | own copy | shared: DoS Accounts |
| Header Sign In / account item | own copy | own copy | shared: DoS Accounts |
| Visitor kept out of wp-admin | own copy | own copy | shared: DoS Accounts |
| Signed-in dashboard | own copy (seller dashboard) | own copy (Open House Planner) | shared: DoS Accounts (tabs from DoS REVNM Members) |
| Privacy export / erase | own copy | own copy | shared: DoS Accounts |
| Member email list, unsubscribe | — | — | shared: DoS Accounts |
| Weekly sign-up report to the owner | — | — | shared: DoS Accounts |
| Lead delivery off the site | own copy (agent requests: email plus signed webhook) | none (accounts stay in WordPress) | none |
| Home value from nearby sales | n8n home value service, own display | — | same n8n service, own display (DoS REVNM Members) |
| City search | shared: DoS City Search | shared: DoS City Search | shared: DoS City Search |
| GitHub updater | shared copy (from 0.32.0) | own updater in OHI Core | shared copy |
| Site styles | inside FSBO Core | inside OHI Core | shared pattern: DoS REVNM Styles |

## Live sites (public signals)

| Site | Theme | Detected plugins | DoS / custom code seen |
|---|---|---|---|
| realestatevaluesnearme.com | Themify | Site Kit, TablePress Premium, WPForms, Akismet, All In One Security (`aios`) | DoS City Search, DoS Market Images, `revnm/v1` REST routes |
| bestrealestateagentsnearme.com | Themify + Builder | WPConsent cookie banner, WPForms | none visible; BREANM plugins likely present but silent |
| departmentofsearch.com | Themify (dos-magazine-child) | LiteSpeed Cache, Hostinger suite (Reach, Tools, AI Assistant, Onboarding, Amplitude), an MCP endpoint | child theme only |
| kenmoreteam.com | Astra + Beaver Builder | Yoast, Redirection, Wordfence, Formidable Pro, IDX Broker, Google Reviews widget, Schema Monkee, AI Rank Repair (WP Engine host) | none visible |
| shotandabeer.com | Themify + PTB | Contact Form 7, WPForms, FooBox/FooGallery, SiteGround Optimizer, Akismet | `saab_` taxonomies (Themify PTB) |
| outdoorseatingnearme.com | Themify + Landing | All in One SEO, TablePress Premium, UserFeedback, Akismet | none visible |
| bestmortgagebrokersnearme.com | — | not WordPress: redirects to a `l.ink` link-in-bio page | — |
| Open Houses In sites | — | not scanned yet (domain list needed) | — |

## Replacing third-party plugins

Policy: any plugin we didn't build gets replaced by a DoS plugin once a DoS
plugin covers what the site actually uses. Until then it stays, and the missing
pieces are listed here as build work.

### Ready, or close (DoS Toolkit already does most of it)

| Third-party | Site(s) | DoS replacement | Gaps to close before swapping |
|---|---|---|---|
| BREANM Clear Image Titles, BREANM Plugin Downloader, Media Usage Manager, Page Tags Tools, Last Updated Column | wherever installed (confirm) | Toolkit: Images + Utilities | None known; these were folded in already |
| SAAB Toolkit | shotandabeer | Toolkit: SEO + Images | Confirm parity on the live site |
| Redirection | kenmoreteam | Toolkit: Redirects & 404s | Importer for existing Redirection rules; Toolkit is exact-path only, so any regex rules need support or rewriting |
| Schema Monkee, AI Rank Repair | kenmoreteam | Toolkit: SEO schema + AI Search | Check what each actually outputs on the site |
| Yoast SEO | kenmoreteam | Toolkit: SEO | Per-post SEO title override (Toolkit uses the WP title); importer for Yoast titles/descriptions; XML sitemap (WP core can cover) |
| All in One SEO | outdoorseatingnearme | Toolkit: SEO | Same as Yoast, plus **AIOSEO is missing from the Toolkit's conflict check**, so enabling the SEO module beside it today would double the meta tags |

### Buildable, not built yet

| Third-party | Site(s) | Possible DoS plugin | Notes |
|---|---|---|---|
| Site Kit by Google | realestatevaluesnearme | Toolkit: Analytics tag | Site Kit is mostly a GA/GSC tag plus dashboards; a tag-only module is small |
| WPConsent cookie banner | bestrealestateagentsnearme | DoS - Consent | Small, but legal behaviour matters; ties into the analytics tag |
| Google Reviews widget | kenmoreteam | DoS - Reviews | Needs Places API key and caching |
| FooBox / FooGallery | shotandabeer | DoS SAAB Gallery (`plugins/dos-saab-gallery`) | 204 galleries in one album at /photo-galleries/ plus at least 2 posts with `[foogallery]`. 0.1.0 imports them at the same addresses and replaces FooBox; remove this row once both plugins are deleted |
| TablePress Premium | realestatevaluesnearme, outdoorseatingnearme | DoS - Tables | **On the roadmap.** Standalone plugin since it owns data. Needs: inventory of which TablePress features the sites use (sorting, search, responsive, imports), an importer for existing tables, and shortcode compatibility so pages don't break on swap |
| UserFeedback | outdoorseatingnearme | — | Probably just remove |
| WPForms, Contact Form 7, Formidable Pro | several | DoS - Forms (later) | Bigger job: spam, email delivery, entries; consolidate to one form plugin first |

### Keep (not worth replacing)

| Plugin | Why |
|---|---|
| Akismet, Wordfence, All In One Security | Security needs a vendor's threat data and constant updates |
| LiteSpeed Cache, SiteGround Optimizer, WP Engine plugins | Tied to the host's server cache |
| IDX Broker | Licensed MLS data feed |
| Themify Builder / PTB, Astra, Beaver Builder | Theme/page-builder stack; replacing means a redesign |
| Hostinger suite (Reach, AI Assistant, Onboarding, Amplitude, Tools) | Not replace — **remove** whatever isn't used |

## Early observations

- **DoS City Search and DoS OHI City Search** are near-duplicates → merge into one `DoS - City Search` with per-site settings.
- **SEO overlap:** kenmoreteam (Yoast) and outdoorseatingnearme (AIOSEO) run third-party SEO; the Toolkit SEO module stands down when those are active, so a swap is a decision, not automatic.
- **Forms:** three different form plugins across sites (WPForms, CF7, Formidable). Out of scope for DoS plugins, but worth standardizing.
- bestmortgagebrokersnearme has an empty plugin repo and no WordPress site → archive that repo.
