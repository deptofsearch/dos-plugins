# Changelog

Every entry says why, not only what. The reasoning is the part that stops a
later change quietly undoing a deliberate decision.

Versions are the plugin's, tagged `dos-market-images-v<version>`.

## 1.13.0

Headings and links now point at the city pages people search for (`includes/link-targets.php`). An audit on 2026-12-25 found three gaps, and Department of Search LLC approved fixing all three.

**City pages had no main heading.** Template v2 pages now open with an `<h1>` under the breadcrumb, built from the page title: "Kennewick, WA home values: what's my home worth?", or "homes for sale" in states that don't publish sale prices.

**State pages sent most of their links to pages kept out of Google.** Of 19,198 city links, 3,035 went to indexable pages. Those cities now come first, and the rest sit in a folded list below. The `_revnm_noindex` flag is read on each render, so a city moves up by itself when its flag is cleared. The page's filter box still searches both lists.

**Old posts repeated the same two phrases as links to the homepage.** Posts Google may index now link once to their city page as "Seattle home values", and their other homepage links become plain text. Search Console shows no searches for "real estate values near me", while "<city> home values" is the most common pattern. Hidden posts are left alone.

All of it happens at display time (the_content, priority 21), so no saved page changes. It starts on six trial pages. `POST revnm/v1/link-targets {"mode":"all"}` turns it on everywhere, `trial` goes back and `off` stops it, without a release. The filter `dos_mi_link_targets` (false) turns it off. It is passed `heading`, `states` or `posts`, so one part can be turned off alone.

## 1.12.0

Older posts redirect to the guide that replaces them (`includes/guide-redirects.php`). The blog had several thin posts on each of three Seattle topics, and one good guide per topic now replaces them. 22 posts 301 to three guides and leave the sitemap.

A post redirects only while its guide is published. The guides go out a week apart, so each set of redirects switches on by itself and never points at a page that isn't there. Two posts on nearby subjects (late property taxes, and taxes on rentals) stay as they are because no guide covers them. The filter `dos_mi_guide_redirects` (false) turns it off.

## 1.11.0

The site must not name an individual, and two things still did. Department of Search LLC approved fixing both on 2026-12-24 (`includes/brand-only.php`).

**Accounts.** WordPress lists its authors in a users sitemap and at `/wp/v2/users`. The sitemap is gone, and the route answers only signed-in users. The filter `dos_mi_hide_accounts` (false) brings both back.

**Image filenames.** 282 generated images were uploaded with their creator's name in front. `POST revnm/v1/media-prefix` renames the files, updates every reference in the database, and redirects the old addresses. The old and new prefixes must be the same length, because builder and widget data is serialized with string lengths. That makes a direct SQL replace safe, and running it again with the prefixes swapped undoes it. The prefixes are parameters, not written in this public file. Every step is a dry run unless `dry_run` is literally `false`.

## 1.10.0

One URL per state search. `/washington-home-values-by-city/` and `/washington/` target the same searches, as do Oregon's and California's, so they compete with each other in Google. Department of Search LLC decided (2026-12-15) to redirect each roundup post to its state hub and have the hub carry the roundup.

The three posts now 301 to their hubs and leave the sitemap. Each hub shows its roundup below its city list, with a link to it at the top. The content is read from the post at display time (`includes/state-roundups.php`, the_content priority 22), so the monthly n8n workflow keeps writing to the post as before and the hub follows without a change to either saved page. Nothing redirects unless both the post and the hub are published. The filter `dos_mi_state_roundups` (false) turns it off and the posts come back.

Only Washington, Oregon and California are covered, because those are the three that were approved.

## 1.9.1

No personal names in the plugin's files. The plugin's changelog, readme and
other files are publicly readable on the site under /wp-content/plugins/, and
realestatevaluesnearme.com must not name an individual. Decisions are now
credited to Department of Search LLC. Nothing else changes.

## 1.9.0

A hero image on city pages that use template v2. Department of Search LLC picked the "Cards" look (2026-12-16), which opens with the place's WPA poster. Process City's content has no image slot, and changing every page's saved content would take a full re-render, so `includes/city-hero.php` adds it at display time instead (the_content, priority 21). It puts `<figure class="revnm-hero">` in front of `<div class="revnm-city revnm-city--v2">`, using the city's own image from Tools > Market Images when there is one, otherwise the state's image, found from the page's breadcrumb link. It adds nothing when the page has a featured image (the theme already prints that), when the image is hidden in Tools > Market Images, or on pages still on the old template. The filter `dos_mi_city_hero` (false) turns it off. Styling is in DoS REVNM Styles 0.3.0.



No WPForms lead form on REVNM pages. Department of Search LLC asked (2026-12-15) for the WPForms shortcode to come off every city page and any other page. A read-only count found it on 28,228 pages, all form 6585, and on no posts or reusable blocks. Process City writes it into each page's saved content and puts it back on every refresh, and the site's edge rate-limits REST bursts, so rewriting every page would take days and not stick. Department of Search LLC chose to remove it at display time first and clean the saved content later, when pages move to the new city template (which has no form).

`includes/no-lead-form.php` filters `the_content` at priority 8, before `wpautop` and `do_shortcode`, and removes the `revnm-cta` box that held the form, the outro sentence pointing at it, the per-form centring `<style>` from Center Form Fields, and any other `[wpforms]` shortcode. WPForms and its saved entries are untouched: the existing subscribers get a dashboard invitation later (plan item D6). The filter `dos_mi_strip_lead_form` (false) turns it off. Tested against the real saved content of /kennewick-wa/.

## 1.8.1

The old city URL redirects from 1.8.0 never fired on the live site. Every old URL still returned 404 with the theme's error page, even though the release was installed: the `revnm/v1/noindex` route was live. The tests passed, so the logic is right. The likely cause is that something on the live stack marks the request 404 only after `template_redirect`, or gives a different `REQUEST_URI`. The check now runs twice, once at `template_redirect` priority 1 and once from `template_include`, the last point before output. It also reads the path from `$wp->request` when WordPress has parsed one. Every 404 it handles gets an `X-DOS-Old-Slug: redirect|nomatch|nested` header, so the behaviour can be confirmed from outside without logging in.

## 1.8.0

Lets the site tell Google which pages to index, and redirects the old city URLs that still 404. This is part of the recovery from the site-wide drop in search traffic on 2026-09-13. Search Console showed no manual action. Impressions went from 40 to 80 a day to 0 to 4, and average position from about 25 to about 80. At that point the site had about 19,400 templated city pages, many built on a handful of sales, plus about 970 "how X affects Seattle home values" posts that are close variants of each other. The plan is to put fewer, better pages in front of Google. The full audit and dry run are in the project thread.

1.7.0 is the REVNM style layer, PR #95. This release changes different files, so the two can merge in either order. If #95 lands after this release, it needs to bump the version past 1.8.0.

**The noindex flag.** A page or post with the meta `_revnm_noindex` set to `'1'` gets a `noindex, follow` robots tag and is left out of the core sitemap. It stays live for visitors and the city search, and links through it still count. Nothing is drafted or deleted, so a page comes back by clearing the flag. A drafted page 404s and loses its links, which is why the flag is used instead.

**Who sets it.** n8n sets it through `POST revnm/v1/noindex` with `{ids, noindex, dry_run}`. The endpoint takes up to 500 IDs per call. It only writes when `dry_run` is literally `false`, so a malformed call can only report. It writes post meta only, so modified dates (and the "Updated" labels shown from them) stay as they are. `GET revnm/v1/noindex` lists the flagged IDs. The rule the pipeline applies to city pages is 10 or more sales in 30 days and a population of 10,000 or more, which Department of Search LLC chose on 2026-12-15. The rule lives in n8n and not here, so it can change without a release.

**Old city URLs.** A 404 on a single-segment `/<city>-<st>-whats-my-home-worth/` gets a 301 to `/<city>-<st>/` if that page is published. Otherwise it goes to the state hub (for example `/washington/`), and if there's no hub, to `/by-state/`. Search Console listed 59 of these plus `/medina-wa-2/`, which is handled in `dos_mi_old_slug_extra()`. The rule only acts on a 404, so it can never shadow a live page. The ZIP versions (`/.../in-98103/`) already redirect elsewhere, so nested paths are left alone.

**Off switch.** `add_filter( 'dos_mi_index_control', '__return_false' )` turns off the robots tag, the sitemap filter and the redirects, all without a release.

## 1.6.0

Market Images now updates itself from this repository's releases, like DoS
Toolkit. Behaviour on the front end is unchanged apart from one bug fix.

**The update path.** The plugin carries the shared updater
(`includes/class-dos-github-updater.php`, one copy kept in `shared/` and
checked byte-for-byte by a test) and the headers WordPress needs to route
updates to it: `Plugin URI` and `Update URI`. It looks for tags
`dos-market-images-v<version>` and the asset `dos-market-images.zip`, so a
Toolkit or City Search release is never offered to this plugin. It starts on
load rather than only in the admin, because WP-Cron runs the update check too.

The updater has to be installed by hand once, as 1.5.2 does not contain it.
After that the site updates from the Plugins screen.

**Names.** The plugin, its Tools page and the page heading now read "DoS -
Market Images", matching the other DoS plugins in the Plugins list. The menu
entry stays "Market Images": it sits under Tools, where "DoS" says nothing.

**The shortcode bug.** `[revnm_state_buttons]` was registered as the function
itself, so WordPress passed the shortcode's attributes (an empty string for a
bare tag) into the function's `$counts` parameter. That parameter is the
by-state page's city counts. It worked only because nothing indexed into an
empty string; any attribute whose name matched a state slug would have
printed a city count the author never wrote. Both shortcodes are now wrapped
in closures that call the functions with no arguments. The by-state page still
passes its real counts when it calls the function directly.

**Tests.** `tests/test-market-images.php` covers the markup surgery that
rewrites page content (`dos_mi_div_end` on nested and unbalanced markup, the
state hero moving the filter into the card and leaving other pages alone),
the topics and buttons map parsing, and the shortcode wrapper. The wrapper
test was confirmed to fail with the old registration.

## 1.5.2 and earlier

Shipped before this repository, as a ZIP uploaded by hand. There is no history
here for those versions.
